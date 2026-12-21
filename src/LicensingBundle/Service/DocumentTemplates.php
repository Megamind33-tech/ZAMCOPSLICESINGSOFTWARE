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
use function array_merge;
use function htmlspecialchars;
use function implode;
use function preg_match;
use function preg_replace_callback;
use function sprintf;
use const ENT_QUOTES;

/**
 * Operator-customisable receipts and licences. Wording uses {{placeholders}}; everything is
 * HTML-escaped on render, so a template can change the look and text but cannot inject markup.
 */
final readonly class DocumentTemplates
{
    /** @var array<string, string> */
    public const array DEFAULTS = [
        'organisation_name' => 'ZAMCOPS',
        'address' => '',
        'title' => '',
        'body' => '',
        'footer' => 'This document is issued electronically and can be verified online.',
        'accent_colour' => '#1d4ed8',
        'signatory_name' => '',
        'signatory_title' => '',
        'logo_url' => '',
    ];

    /** @var array<string, array{title: string, body: string}> */
    private const array KIND_DEFAULTS = [
        'receipt' => ['title' => 'Official Receipt', 'body' => 'Received from {{client}} the sum of {{amount}} on {{date}}. Receipt {{number}} for payment {{payment_reference}}.'],
        'partial_receipt' => ['title' => 'Partial Payment Receipt', 'body' => 'Received from {{client}} a partial payment of {{amount}} on {{date}}. Receipt {{number}}. Allocated to date: {{allocated}}.'],
        'licence' => ['title' => 'Licence Certificate', 'body' => 'This certifies that {{client}} is licensed as {{licence_type}} ({{units}} {{unit_label}}), licence {{number}}, valid from {{valid_from}} until {{valid_until}}.'],
    ];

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

        if (isset($settings['accent_colour']) && 1 !== preg_match('/^#[0-9a-fA-F]{6}$/', $settings['accent_colour'])) {
            throw LicensingException::because('The accent colour must be a hex colour such as #1d4ed8.');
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

    /**
     * @param array<string, string> $values placeholder values, e.g. ['client' => 'Acme Ltd']
     */
    public function render(DocumentTemplate $template, array $values): string
    {
        $settings = array_merge(self::DEFAULTS, self::KIND_DEFAULTS[$template->getKind()->value], $template->getSettings());
        $e = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES);
        $fill = static fn (string $text): string => $e((string) preg_replace_callback(
            '/\{\{(\w+)\}\}/',
            static fn (array $m): string => $values[$m[1]] ?? '',
            $text,
        ));

        $logo = '' !== $settings['logo_url'] ? sprintf('<img class="logo" src="%s" alt="">', $e($settings['logo_url'])) : '';
        $signature = '' !== $settings['signatory_name'] ? sprintf('<p class="signatory">%s<br><small>%s</small></p>', $e($settings['signatory_name']), $e($settings['signatory_title'])) : '';

        return sprintf(
            '<div class="doc" style="border-top:6px solid %s">%s<h1>%s</h1><p class="org">%s<br>%s</p><h2>%s</h2><p>%s</p>%s<p class="verify">Verification code: %s</p><footer>%s</footer></div>',
            $e($settings['accent_colour']),
            $logo,
            $e($settings['organisation_name']),
            $e($settings['organisation_name']),
            $e($settings['address']),
            $e($settings['title']),
            $fill($settings['body']),
            $signature,
            $e($values['verification_code'] ?? ''),
            $fill($settings['footer']),
        );
    }
}
