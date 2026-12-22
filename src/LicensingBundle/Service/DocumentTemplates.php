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
use function array_diff_key;
use function array_keys;
use function implode;
use function preg_match;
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
        'organisation_full_name' => 'Zambia Collective Organizations Performing Society',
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

        if (isset($settings['logo_url']) && '' !== $settings['logo_url'] && 1 !== preg_match('#^(https://|/)#', $settings['logo_url'])) {
            throw LicensingException::because('The logo must be an https:// URL or a site-relative path.');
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

    public function current(DocumentKind $kind): DocumentTemplate
    {
        $template = $this->entityManager->getRepository(DocumentTemplate::class)->findOneBy(['kind' => $kind, 'active' => true]);

        if ($template instanceof DocumentTemplate) {
            return $template;
        }

        return new DocumentTemplate($kind, 0, [], 'default', DateTimeImmutable::createFromInterface($this->clock->now()));
    }
}
