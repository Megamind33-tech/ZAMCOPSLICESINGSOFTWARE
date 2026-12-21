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
use function nl2br;
use function preg_replace_callback;
use function sprintf;
use function trim;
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
        $kind = $template->getKind();
        $settings = array_merge(self::DEFAULTS, self::KIND_DEFAULTS[$kind->value], $template->getSettings());
        $e = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES);
        $fill = static fn (string $text): string => $e((string) preg_replace_callback(
            '/\{\{(\w+)\}\}/',
            static fn (array $m): string => $values[$m[1]] ?? '',
            $text,
        ));

        $logo = '' !== $settings['logo_url'] ? sprintf('<img class="logo" src="%s" alt="">', $e($settings['logo_url'])) : '';
        $signature = '' !== $settings['signatory_name']
            ? sprintf('<div class="sign"><div class="line"></div>%s<small>%s</small></div>', $e($settings['signatory_name']), $e($settings['signatory_title']))
            : '';

        $head = sprintf(
            '<header>%s<div><div class="org">%s</div><div class="addr">%s</div></div></header>',
            $logo,
            $e($settings['organisation_name']),
            nl2br($e($settings['address'])),
        );

        $verify = sprintf(
            '<div class="verify">Verification code <b>%s</b><br>%s</div>',
            $e($values['verification_code'] ?? ''),
            $e($values['verification_url'] ?? ''),
        );

        $foot = sprintf('<footer>%s</footer>', $fill($settings['footer']));

        if (DocumentKind::Licence === $kind) {
            $rows = [
                'Licence number' => $values['number'] ?? '',
                'Licence type' => $values['licence_type'] ?? '',
                'Licensed to' => $values['client'] ?? '',
                'Coverage' => trim(($values['units'] ?? '') . ' ' . ($values['unit_label'] ?? '')),
                'Valid from' => $values['valid_from'] ?? '',
                'Valid until' => $values['valid_until'] ?? '',
                'Status' => $values['status'] ?? '',
            ];
            $body = sprintf('<div class="cert">%s<h2>%s</h2><p class="lead">%s</p>%s%s%s</div>', $head, $e($settings['title']), $fill($settings['body']), $this->table($rows, $e), $signature, $verify);

            return $this->page($body . $foot, $settings['accent_colour'], 'licence');
        }

        $rows = [
            'Receipt number' => $values['number'] ?? '',
            'Date' => $values['date'] ?? '',
            'Received from' => $values['client'] ?? '',
            'Payment reference' => $values['payment_reference'] ?? '',
            'Invoice' => $values['invoice_number'] ?? '',
        ];
        $banner = '';

        if (DocumentKind::PartialReceipt === $kind) {
            $rows['Applied to invoice so far'] = $values['allocated'] ?? '';
            $rows['Balance still due'] = $values['balance'] ?? '';
            $banner = '<div class="banner">PART PAYMENT. This is not a final receipt and is not a licence. A licence is issued only when the invoice is paid in full.</div>';
        }

        $body = sprintf(
            '%s<h2>%s</h2>%s<div class="amount"><span>Amount received</span><b>%s</b></div><p class="lead">%s</p>%s%s%s',
            $head,
            $e($settings['title']),
            $banner,
            $e($values['amount'] ?? ''),
            $fill($settings['body']),
            $this->table($rows, $e),
            $signature,
            $verify,
        );

        return $this->page($body . $foot, $settings['accent_colour'], 'receipt');
    }

    /**
     * @param array<string, string> $rows
     */
    private function table(array $rows, callable $e): string
    {
        $html = '';

        foreach ($rows as $label => $value) {
            if ('' !== $value) {
                $html .= sprintf('<tr><th>%s</th><td>%s</td></tr>', $e($label), $e($value));
            }
        }

        return '<table>' . $html . '</table>';
    }

    private function page(string $content, string $accent, string $class): string
    {
        $css = 'body{margin:0;background:#e5e7eb;font:14px/1.5 Helvetica,Arial,sans-serif;color:#111827}'
            . '.doc{box-sizing:border-box;width:794px;min-height:1000px;margin:24px auto;background:#fff;padding:48px 56px;border-top:10px solid ' . $accent . ';position:relative}'
            . '.doc.licence{border:6px double ' . $accent . ';padding:56px;text-align:center}'
            . 'header{display:flex;gap:16px;align-items:center;margin-bottom:24px}.licence header{justify-content:center}'
            . '.logo{height:56px}.org{font-size:22px;font-weight:700;color:' . $accent . '}.addr{color:#6b7280;font-size:12px}'
            . 'h2{font-size:26px;letter-spacing:.04em;text-transform:uppercase;margin:8px 0 16px}'
            . '.banner{background:#fef3c7;border:1px solid #f59e0b;color:#92400e;padding:10px 14px;border-radius:6px;margin-bottom:16px;font-weight:600}'
            . '.amount{background:#f3f4f6;border-left:6px solid ' . $accent . ';padding:14px 18px;margin-bottom:16px}'
            . '.amount span{display:block;color:#6b7280;font-size:12px;text-transform:uppercase}.amount b{font-size:30px}'
            . '.lead{font-size:16px;margin:16px 0}table{border-collapse:collapse;width:100%;margin:12px 0;text-align:left}'
            . 'th{width:34%;color:#6b7280;font-weight:600;padding:8px 10px;border-bottom:1px solid #e5e7eb}td{padding:8px 10px;border-bottom:1px solid #e5e7eb;font-weight:600}'
            . '.sign{margin-top:48px;width:260px}.licence .sign{margin-left:auto;margin-right:auto}.sign .line{border-top:1px solid #111827;margin-bottom:4px}.sign small{display:block;color:#6b7280}'
            . '.verify{margin-top:32px;padding:10px;border:1px dashed #9ca3af;font-size:12px;color:#374151;word-break:break-all}'
            . 'footer{position:absolute;left:56px;right:56px;bottom:24px;color:#6b7280;font-size:11px;text-align:center}';

        return sprintf('<!doctype html><meta charset="utf-8"><style>%s</style><div class="doc %s">%s</div>', $css, $class, $content);
    }
}
