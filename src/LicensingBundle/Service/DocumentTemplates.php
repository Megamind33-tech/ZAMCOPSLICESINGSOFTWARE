<?php

declare(strict_types=1);

/*
 * This file is part of SolidInvoice project.
 *
 * (c) Pierre du Plessis <open-source@solidworx.co>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace SolidInvoice\LicensingBundle\Service;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\FinanceBundle\Service\AuditTrail;
use SolidInvoice\FinanceBundle\Service\FinanceTransaction;
use SolidInvoice\LicensingBundle\Entity\DocumentTemplate;
use SolidInvoice\LicensingBundle\Enum\DocumentKind;
use SolidInvoice\LicensingBundle\Exception\LicensingException;
use function array_diff;
use function array_diff_key;
use function array_filter;
use function array_flip;
use function array_intersect;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_merge;
use function array_values;
use function implode;
use function preg_match;
use function preg_match_all;
use function sprintf;
use function str_replace;

/**
 * Operator-customisable receipts and licences. Wording uses {{placeholders}}; everything is
 * HTML-escaped on render, so a template can change the look and text but cannot inject markup.
 */
final readonly class DocumentTemplates
{
    /** @var array<string, string> */
    public const array DEFAULTS = [
        'organisation_name' => 'ZAMCOPS',
        'organisation_full_name' => 'Zambian Music Copyright Protection Society',
        'tagline' => 'Licensing Management System',
        'address' => "Anchor House, 3rd Floor, Cairo Road\nP.O. Box 51259, Lusaka, Zambia",
        'tel' => '+260 211 229270',
        'email' => 'info@zamcops.org',
        'website' => 'www.zamcops.org',
        'tpin' => '1002329955',
        'ministry_line' => 'MINISTRY OF INFORMATION AND BROADCASTING SERVICES',
        'bank_account_name' => 'ZAMCOPS',
        'bank_account_number' => '9130000041991',
        'bank_name' => 'Stanbic Bank',
        'bank_branch' => 'Industrial',
        'bank_branch_code' => '040007',
        'bank_swift' => 'SBICZMLX',
        'show_bank_details' => '1',
        'title' => '',
        'body' => '',
        'footer' => 'This document is issued electronically and can be verified online.',
        'primary_colour' => '#0d0d0d',
        'accent_colour' => '#ff4d00',
        'signatory_name' => '',
        'signatory_title' => 'Authorised Licensing Officer',
        'seal_text' => 'OFFICIAL SEAL',
        'logo_url' => '',
        'signature_url' => '',
    ];

    /** What can be changed, by subject. A document only has those that are printed on it. */
    private const array FIELDS = [
        'design' => ['title', 'logo_url', 'primary_colour', 'accent_colour'],
        'wording' => ['body', 'footer'],
        'signature' => ['signatory_name', 'signatory_title', 'signature_url', 'seal_text'],
        'organisation' => ['organisation_name', 'organisation_full_name', 'tagline', 'address', 'tel', 'email', 'website', 'ministry_line'],
        'bank' => ['show_bank_details', 'bank_name', 'bank_branch', 'bank_account_name', 'bank_account_number', 'bank_branch_code', 'bank_swift', 'tpin'],
    ];

    private const array NOT_ON_A_RECEIPT = ['body', 'organisation_full_name', 'ministry_line', 'seal_text'];

    private const array NOT_ON_A_LICENCE = ['tagline', 'tel', 'email', ...self::FIELDS['bank']];

    /** The same on every document, unlike the title, colours and wording. */
    private const array SHARED = ['logo_url', ...self::FIELDS['organisation'], ...self::FIELDS['bank']];

    /** What the wording can take from the record the document is made for. */
    private const array PLACEHOLDERS = [
        'receipt' => ['client', 'number', 'date', 'amount', 'invoice_number', 'payment_reference', 'issued_by'],
        'partial_receipt' => ['client', 'number', 'date', 'allocated', 'invoice_total', 'balance', 'invoice_number', 'payment_reference', 'issued_by'],
        'licence' => ['client', 'number', 'licence_type', 'units', 'unit_label', 'valid_from', 'valid_until', 'issued_on', 'issued_by'],
    ];

    /** @var array<string, array<string, string>> */
    private const array KIND_DEFAULTS = [
        'receipt' => ['title' => 'RECEIPT', 'footer' => 'Thank you for your payment. This receipt is valid only with the verification code shown.'],
        'partial_receipt' => ['title' => 'PARTIAL RECEIPT', 'footer' => 'Part payment received. A licence is issued only when the invoice is paid in full.'],
        'licence' => [
            'title' => 'CERTIFICATE OF LICENSE',
            'primary_colour' => '#0a1628',
            'accent_colour' => '#c8993a',
            'body' => 'is hereby granted a license to publicly perform and broadcast musical works protected under the Copyright and Neighbouring Rights Act, Cap. 406 of the Laws of Zambia, in accordance with the terms and conditions of the ZAMCOPS licensing agreement, subject to payment of the prescribed annual license fee.',
            'footer' => 'This certificate must be prominently displayed at the licensed premises at all times.',
        ],
    ];

    /**
     * @return array<string, string>
     */
    public static function kindDefaults(DocumentKind $kind): array
    {
        return self::KIND_DEFAULTS[$kind->value];
    }

    /**
     * @return array<string, list<string>> subject => settings
     */
    public static function fields(DocumentKind $kind): array
    {
        $unused = DocumentKind::Licence === $kind ? self::NOT_ON_A_LICENCE : self::NOT_ON_A_RECEIPT;

        return array_filter(array_map(static fn (array $fields): array => array_values(array_diff($fields, $unused)), self::FIELDS));
    }

    /**
     * @return list<string>
     */
    public static function placeholders(DocumentKind $kind): array
    {
        return self::PLACEHOLDERS[$kind->value];
    }

    /**
     * Everything the template is made of, whether it was changed or not.
     *
     * @return array<string, string>
     */
    public static function settingsOf(DocumentTemplate $template): array
    {
        return array_merge(self::DEFAULTS, self::kindDefaults($template->getKind()), $template->getSettings());
    }

    public function __construct(
        private EntityManagerInterface $entityManager,
        private FinanceTransaction $transaction,
        private AuditTrail $audit,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param array<string, string> $settings only the keys in DEFAULTS are accepted
     */
    public function publish(DocumentKind $kind, array $settings, Actor $by): DocumentTemplate
    {
        $unknown = array_diff_key($settings, self::DEFAULTS);

        if ([] !== $unknown) {
            throw LicensingException::because(sprintf('Unknown template setting(s): %s.', implode(', ', array_keys($unknown))));
        }

        foreach (['accent_colour', 'primary_colour'] as $colour) {
            if (isset($settings[$colour]) && 1 !== preg_match('/^#[0-9a-fA-F]{6}$/', $settings[$colour])) {
                throw LicensingException::because(sprintf('The %s must be a hex colour such as #1d4ed8.', str_replace('_', ' ', $colour)));
            }
        }

        foreach (['logo_url', 'signature_url'] as $image) {
            if (isset($settings[$image]) && '' !== $settings[$image] && 1 !== preg_match('#^(https://|/|data:image/(png|jpeg);base64,)#', $settings[$image])) {
                throw LicensingException::because(sprintf('The %s must be a PNG or JPEG image, an https:// URL or a site-relative path.', str_replace('_url', '', $image)));
            }
        }

        preg_match_all('/\{\{(.*?)}}/s', ($settings['body'] ?? '') . ($settings['footer'] ?? ''), $used);
        $unknown = array_diff($used[1], self::placeholders($kind));

        if ([] !== $unknown) {
            throw LicensingException::because(sprintf('The wording uses {{%s}}, which this document does not have.', implode('}}, {{', $unknown)));
        }

        return $this->transaction->run(function () use ($kind, $settings, $by): DocumentTemplate {
            $repository = $this->entityManager->getRepository(DocumentTemplate::class);
            $latest = $repository->findOneBy(['kind' => $kind], ['version' => 'DESC']);
            $version = $latest instanceof DocumentTemplate ? $latest->getVersion() + 1 : 1;

            $template = new DocumentTemplate($kind, $version, $settings, $by->label, DateTimeImmutable::createFromInterface($this->clock->now()));

            foreach ($repository->findBy(['kind' => $kind, 'active' => true]) as $previous) {
                $previous->retire();
            }

            $this->entityManager->persist($template);
            $this->entityManager->flush();
            $this->audit->record('template.published', 'DocumentTemplate', $kind->value . ':v' . $version, $by, ['version' => $version]);

            return $template;
        });
    }

    /**
     * Publishes what was changed in the editor. Without a change there is no new version.
     *
     * @param array<string, string> $settings
     * @param bool                  $everywhere whether the other documents get the same logo, organisation and bank details
     *
     * @return list<DocumentTemplate> the new versions
     */
    public function change(DocumentKind $kind, array $settings, bool $everywhere, Actor $by): array
    {
        return $this->transaction->run(function () use ($kind, $settings, $everywhere, $by): array {
            $published = [];

            foreach ($everywhere ? DocumentKind::cases() : [$kind] as $document) {
                $now = self::settingsOf($this->current($document));
                // Only what this document shows was in front of whoever changed it.
                $shared = array_intersect_key($settings, array_flip(array_intersect(self::SHARED, array_merge(...array_values(self::fields($kind))))));
                $new = array_merge($now, $document === $kind ? $settings : $shared);

                if ($new !== $now) {
                    $published[] = $this->publish($document, $new, $by);
                }
            }

            return $published;
        });
    }

    /**
     * An earlier version, or 0 for the design the system came with.
     */
    public function version(DocumentKind $kind, int $version): ?DocumentTemplate
    {
        return 0 === $version ? $this->draft($kind) : $this->entityManager->getRepository(DocumentTemplate::class)->findOneBy(['kind' => $kind, 'version' => $version]);
    }

    /**
     * @return list<DocumentTemplate> latest first
     */
    public function history(DocumentKind $kind): array
    {
        return $this->entityManager->getRepository(DocumentTemplate::class)->findBy(['kind' => $kind], ['version' => 'DESC'], 20);
    }

    /**
     * A template that is not saved.
     *
     * @param array<string, string> $settings
     */
    public function draft(DocumentKind $kind, array $settings = []): DocumentTemplate
    {
        return new DocumentTemplate($kind, 0, $settings, 'default', DateTimeImmutable::createFromInterface($this->clock->now()));
    }

    public function current(DocumentKind $kind): DocumentTemplate
    {
        $template = $this->entityManager->getRepository(DocumentTemplate::class)->findOneBy(['kind' => $kind, 'active' => true]);

        if ($template instanceof DocumentTemplate) {
            return $template;
        }

        return $this->draft($kind);
    }
}
