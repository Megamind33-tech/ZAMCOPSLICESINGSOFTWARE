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

use const ENT_QUOTES;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Writer\PngWriter;
use SolidInvoice\CoreBundle\Branding\BrandImage;
use SolidInvoice\LicensingBundle\Entity\DocumentTemplate;
use SolidInvoice\LicensingBundle\Enum\DocumentKind;
use function array_filter;
use function base64_encode;
use function explode;
use function htmlspecialchars;
use function implode;
use function mb_strlen;
use function nl2br;
use function preg_match;
use function preg_replace_callback;
use function sprintf;
use function trim;

/**
 * Lays out the ZAMCOPS receipt, partial receipt and licence certificate as A4 HTML.
 *
 * The markup deliberately sticks to tables, solid blocks and mm units so the same HTML renders
 * identically in a browser (live preview, print) and in mPDF (the PDF that is emailed or stored).
 * Everything an operator can edit comes from the template settings; nothing is drawn on a canvas,
 * so text can wrap and grow without overlapping.
 */
final readonly class DocumentRenderer
{
    /**
     * @param array<string, string> $values
     */
    public function render(DocumentTemplate $template, array $values): string
    {
        $kind = $template->getKind();
        $s = DocumentTemplates::settingsOf($template);

        $dark = $this->colour($s['primary_colour'], DocumentTemplates::DEFAULTS['primary_colour']);
        $accent = $this->colour($s['accent_colour'], DocumentTemplates::DEFAULTS['accent_colour']);

        return DocumentKind::Licence === $kind
            ? $this->licence($s, $values, $dark, $accent)
            : $this->receipt($s, $values, $dark, $accent, DocumentKind::PartialReceipt === $kind);
    }

    /**
     * @param array<string, string> $s
     * @param array<string, string> $v
     */
    private function receipt(array $s, array $v, string $dark, string $accent, bool $partial): string
    {
        $e = $this->e(...);
        $fill = fn (string $t): string => $this->fill($t, $v);

        $logo = $this->logo($s, 17);

        $totalRows = '';
        foreach ([
            ['Invoice Total', $v['invoice_total'] ?? '', ''],
            ['Previously Paid', $v['previously_paid'] ?? '', ''],
            ['Amount Paid', $v['allocated'] ?? $v['amount'] ?? '', ' green'],
            ['Balance Due', $v['balance'] ?? '', ' red'],
            ['Held As Credit', $v['credit'] ?? '', ''],
        ] as [$label, $value, $class]) {
            if ('' !== $value) {
                $totalRows .= sprintf('<tr><td class="tl%1$s">%2$s</td><td class="tr%1$s">%3$s</td></tr>', $class, $label, $e($value));
            }
        }

        $totals = $partial
            ? sprintf('<table class="totals">%s</table>', $totalRows)
            : sprintf('<table class="totals"><tr><td class="tl" style="background:%1$s;color:#fff">Amount Received</td><td class="tr" style="background:%1$s;color:#fff;font-size:15pt">%2$s</td></tr></table>', $accent, $e($v['amount'] ?? ''));

        $banner = $partial
            ? '<div class="note">PART PAYMENT. This is not a final receipt and is not a licence. A licence is issued only when the invoice has been paid in full.</div>'
            : '';

        $bank = '1' === $s['show_bank_details'] ? sprintf(
            '<td class="bank"><b style="color:%s">PAYMENT INFO</b><br>Bank: %s%s<br>A/C Name: %s<br>Account: %s<br>Branch Code: %s &nbsp; Swift: %s<br>TPIN: %s<br>Ref: %s</td>',
            $accent,
            $e($s['bank_name']),
            '' !== $s['bank_branch'] ? ' - ' . $e($s['bank_branch']) : '',
            $e($s['bank_account_name']),
            $e($s['bank_account_number']),
            $e($s['bank_branch_code']),
            $e($s['bank_swift']),
            $e($s['tpin']),
            $e($v['invoice_number'] ?? $v['number'] ?? ''),
        ) : '<td></td>';

        $rows = '';
        foreach (array_filter([
            $v['description'] ?? '',
        ]) as $line) {
            $rows .= sprintf('<tr><td class="d">%s</td><td class="a">%s</td></tr>', nl2br($e($line)), $e($v['invoice_total'] ?? $v['amount'] ?? ''));
        }

        $css = $this->css($dark, $accent) . sprintf(
            '.top td{padding:0}'
            . '.band{background:%2$s;color:#cccccc;font-size:8.5pt}.band td{padding:6mm 0}.bigtitle{color:#fff;font-size:30pt;font-weight:bold;text-align:right;letter-spacing:1pt}'
            . '.bar{height:5mm;width:100mm;background:%1$s}.items th{font-size:9.5pt;text-align:left;border-bottom:0.6mm solid %2$s;padding:3mm 0}.items td{padding:2.5mm 0;font-size:11pt}.items .a{text-align:right;font-weight:bold}.items th.a{text-align:right}'
            . '.totals{width:100mm;margin-left:auto;margin-top:6mm;border-collapse:collapse}.totals td{padding:2.4mm 4mm;font-size:11pt;font-weight:bold;white-space:nowrap}.totals .tr{text-align:right}'
            . '.green{color:#16a34a}.red{color:#dc2626}.note{background:#fef3c7;border:0.3mm solid #f59e0b;color:#92400e;padding:3mm 4mm;margin:6mm 0 0;font-size:9pt;font-weight:bold}'
            . '.bank{font-size:9pt;color:#444444;line-height:1.7;width:90mm;vertical-align:top}',
            $accent,
            $dark,
        );

        $body = sprintf(
            '<table class="top" width="100%%"><tr><td width="50%%"><table width="100%%"><tr><td style="padding:11mm 0 5mm 14mm">%1$s</td></tr></table></td>'
            . '<td width="50%%" style="text-align:right;padding:12mm 14mm 0 0;font-size:9pt;color:#1e293b"><b>NO.</b><br><span style="font-size:11pt;font-weight:bold">%2$s</span><br><br><b>DATE</b><br><span style="font-size:11pt;font-weight:bold">%3$s</span></td></tr></table>'
            . '<table class="band" width="100%%" style="margin-top:6mm"><tr><td width="6%%"></td><td width="34%%" style="vertical-align:top;line-height:1.5"><b style="color:#fff">%4$s</b><br>%5$s<br>%6$s</td>'
            . '<td width="28%%" style="vertical-align:top;line-height:1.5"><b style="color:%7$s">BILLED TO</b><br><span style="color:#fff">%8$s</span><br>%9$s<br>%10$s</td>'
            . '<td width="26%%" class="bigtitle">%11$s</td><td width="6%%"></td></tr></table><div class="bar"></div>'
            . '<div style="padding:0 14mm">%12$s<table class="items" width="100%%" style="margin-top:7mm"><tr><th>DESCRIPTION</th><th class="a">TOTAL</th></tr>%13$s</table>%14$s'
            . '<table width="100%%" style="margin-top:7mm"><tr>%15$s<td style="vertical-align:bottom;text-align:right">%16$s</td></tr></table>'
            . '<table width="100%%" style="margin-top:5mm"><tr><td width="30%%">%17$s</td><td width="30%%"></td><td width="40%%" style="text-align:center;vertical-align:bottom">%21$s<div style="border-top:0.3mm solid #111;padding-top:2mm;font-weight:bold;font-size:10pt">%18$s</div><div style="font-size:8pt;color:#64748b">%19$s</div></td></tr></table>'
            . '<p style="font-size:8pt;color:#64748b;margin-top:4mm">%20$s</p></div>',
            $logo,
            $e($v['number'] ?? ''),
            $e($v['date'] ?? ''),
            $e($s['organisation_name']),
            $e($s['tagline']),
            nl2br($e($this->orgLines($s))),
            $accent,
            $e($v['client'] ?? ''),
            $e($v['client_contact'] ?? ''),
            $e($v['client_address'] ?? ''),
            $e($s['title']),
            $banner,
            $rows,
            $totals,
            $bank,
            $e($v['payment_reference'] ?? '') !== '' ? sprintf('<span style="font-size:8pt;color:#64748b">Payment ref: %s</span>', $e($v['payment_reference'] ?? '')) : '',
            $this->qr($v['verification_url'] ?? '', 26),
            $e('' !== $s['signatory_name'] ? $s['signatory_name'] : ($v['issued_by'] ?? '')),
            $e($s['signatory_title']),
            $fill($s['footer']) . ('' !== ($v['verification_code'] ?? '') ? '<br>Verification code: ' . $e($v['verification_code']) : ''),
            $this->signature($s),
        );

        return $this->wrap($css, '', $body);
    }

    /**
     * @param array<string, string> $s
     * @param array<string, string> $v
     */
    private function licence(array $s, array $v, string $navy, string $gold): string
    {
        $e = $this->e(...);
        $fill = fn (string $t): string => $this->fill($t, $v);

        $rows = [
            ['License No.', $v['number'] ?? '', 'License Type', $v['licence_type'] ?? ''],
            ['Issue Date', $v['issued_on'] ?? $v['valid_from'] ?? '', 'Expiry Date', $v['valid_until'] ?? ''],
            ['Contact Person', $v['contact_person'] ?? '', 'Email', $v['email'] ?? ''],
            ['Address', $v['client_address'] ?? '', 'Coverage', trim(($v['units'] ?? '') . ' ' . ($v['unit_label'] ?? ''))],
        ];
        $grid = '';
        foreach ($rows as $i => [$l1, $v1, $l2, $v2]) {
            $grid .= sprintf('<tr style="background:%s"><td class="l">%s</td><td class="v">%s</td><td class="l">%s</td><td class="v">%s</td></tr>', 0 === $i % 2 ? '#f1f5f9' : '#e8eef5', $e($l1), $e($v1), $e($l2), $e($v2));
        }

        $css = $this->css($navy, $gold) . sprintf(
            '.cert{border:1.4mm double %2$s;padding:0;height:283mm}.lg{text-align:center;padding:6mm 0 4mm}.hd{background:%1$s;text-align:center;padding:4mm 0}'
            . '.hd .f{color:#f0d080;font-size:12pt;letter-spacing:1.5pt}.hd .a{color:#94a3b8;font-size:8pt;margin-top:2mm}.hd .m{color:#f0d080;font-size:7pt;margin-top:2mm;letter-spacing:1pt}'
            . '.rule{height:1mm;background:%2$s}.t{text-align:center;color:%1$s;font-size:20pt;font-weight:bold;letter-spacing:6pt;margin-top:8mm}'
            . '.pill{margin:3mm auto 0;width:34mm;background:%2$s;color:%1$s;text-align:center;font-size:9pt;font-weight:bold;padding:1.6mm 0;border-radius:3mm}'
            . '.cert-to{text-align:center;color:#64748b;font-style:italic;font-size:11pt;margin-top:8mm}.name{margin:3mm 8mm;background:%1$s;border-left:1.6mm solid %2$s;color:#fff;font-size:20pt;font-weight:bold;text-align:center;padding:5mm}'
            . '.body{margin:5mm 14mm;text-align:center;font-style:italic;font-family:serif;font-size:10.5pt;color:#334155;line-height:1.7}'
            . '.dt{margin:0 14mm;width:182mm;border-collapse:collapse}.dt th{background:%1$s;color:#f0d080;font-size:9pt;letter-spacing:2pt;text-align:left;padding:2.6mm 4mm}'
            . '.dt .l{color:#64748b;font-size:8pt;padding:3.4mm 4mm;width:22%%}.dt .v{color:%1$s;font-size:10pt;font-weight:bold;width:28%%}'
            . '.valid{margin:3mm 14mm 0;width:182mm;background:%2$s;color:%1$s}.valid td{padding:3mm 5mm;font-size:8pt;font-weight:bold}.valid b{font-size:12pt}'
            . '.sig td{vertical-align:bottom;text-align:center;padding-top:6mm}.seal{width:26mm;height:26mm;border:0.6mm solid %2$s;border-radius:13mm;color:%2$s;font-size:8pt;font-weight:bold;text-align:center;margin:0 auto}'
            . '.fn{text-align:center;color:#64748b;font-style:italic;font-size:8pt;margin:6mm 14mm 0}.ft{background:%1$s;color:#fff;text-align:center;padding:5mm 0;font-size:8pt;border-top:1mm solid %2$s}',
            $navy,
            $gold,
        );

        // A licence is one page: with more to print, the space between the parts gives way.
        if (mb_strlen($v['client'] ?? '') > 40 || mb_strlen($v['client_address'] ?? '') > 45 || mb_strlen($s['body']) > 400) {
            $css .= '.lg{padding:4mm 0 2mm}.t{margin-top:4mm}.cert-to{margin-top:3mm}.name{font-size:14pt;padding:3mm}.body{margin:2mm 14mm;font-size:10pt;line-height:1.5}'
                . '.dt .l{padding:2.4mm 4mm}.dt .v{font-size:8.5pt}.valid td{padding:2mm 5mm}.sig td{padding-top:3mm}.fn{margin-top:2mm}';
        }

        $body = sprintf(
            '<div class="cert"><div class="lg">%23$s</div><div class="hd"><div class="f">%2$s</div><div class="a">%3$s</div>%4$s</div><div class="rule"></div>'
            . '<div class="t">%5$s</div><div class="pill">%6$s</div><div class="cert-to">This is to certify that</div><div class="name">%7$s</div><div class="body">%8$s</div>'
            . '<table class="dt"><tr><th colspan="4">LICENSE DETAILS</th></tr>%9$s</table>'
            . '<table class="valid"><tr><td>VALID FROM<br><b>%10$s</b></td><td style="text-align:right">VALID TO<br><b>%11$s</b></td></tr></table>'
            . '<table class="sig" width="100%%" style="margin:0 14mm;width:182mm"><tr><td width="33%%">%12$s<div style="font-size:7pt;color:#64748b">Scan to verify</div></td><td width="33%%">%13$s</td>'
            . '<td width="34%%">%24$s<div style="border-top:0.3mm solid %14$s;padding-top:2mm;font-weight:bold;font-size:10pt;color:%14$s">%15$s</div><div style="font-size:8pt;color:#64748b">%16$s</div><div style="font-size:8pt;font-weight:bold;color:%14$s">%17$s</div></td></tr></table>'
            . '<p class="fn">%18$s<br>Verify at %19$s &nbsp; Code: %20$s</p>'
            . '<div class="ft" style="position:absolute;left:0;right:0;bottom:0"><b style="font-size:9pt">%1$s &nbsp;&bull;&nbsp; %2$s</b><br>%3$s<br><span style="color:#64748b">Issued: %21$s &nbsp;|&nbsp; Ref: %22$s</span></div></div>',
            $e($s['organisation_name']),
            $e($s['organisation_full_name']),
            $e($this->orgLinesInline($s)),
            '' !== $s['ministry_line'] ? '<div class="m">' . $e($s['ministry_line']) . '</div>' : '',
            $e($s['title']),
            $e(strtoupper($v['status'] ?? '')),
            $e($v['client'] ?? ''),
            $fill($s['body']),
            $grid,
            $e($v['valid_from'] ?? ''),
            $e($v['valid_until'] ?? ''),
            $this->qr($v['verification_url'] ?? '', 24),
            $this->seal($s['seal_text'], $gold),
            $navy,
            $e('' !== $s['signatory_name'] ? $s['signatory_name'] : ($v['issued_by'] ?? '')),
            $e($s['signatory_title']),
            $e($s['organisation_name']),
            $fill($s['footer']),
            // The page to type the code into; the QR code carries the full link.
            $e(str_replace('/' . ($v['verification_code'] ?? ''), '', $v['verification_url'] ?? '')),
            $e($v['verification_code'] ?? ''),
            $e($v['issued_on'] ?? $v['valid_from'] ?? ''),
            $e($v['number'] ?? ''),
            $this->logo($s, 20),
            $this->signature($s),
        );

        return $this->wrap($css, 'background-color:#fdf8ef', $body);
    }

    /**
     * @param array<string, string> $s
     */
    private function logo(array $s, int $mm): string
    {
        return sprintf(
            '<img src="%s" alt="%s" style="height:%dmm">',
            '' !== $s['logo_url'] ? $this->e($s['logo_url']) : 'data:image/png;base64,' . BrandImage::Logo->base64(),
            $this->e($s['organisation_name']),
            $mm,
        );
    }

    /**
     * @param array<string, string> $s
     */
    private function signature(array $s): string
    {
        return '' === $s['signature_url'] ? '' : sprintf('<img src="%s" alt="" style="height:13mm"><br>', $this->e($s['signature_url']));
    }

    private function seal(string $text, string $gold): string
    {
        $words = explode(' ', $text, 2);
        $svg = sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" width="200" height="200" viewBox="0 0 200 200"><circle cx="100" cy="100" r="94" fill="none" stroke="%1$s" stroke-width="6"/><circle cx="100" cy="100" r="80" fill="none" stroke="%1$s" stroke-width="2" opacity="0.6"/>'
            . '<text x="100" y="95" text-anchor="middle" font-family="Helvetica" font-size="22" font-weight="bold" fill="%1$s">%2$s</text><text x="100" y="125" text-anchor="middle" font-family="Helvetica" font-size="22" font-weight="bold" fill="%1$s">%3$s</text></svg>',
            $gold,
            $this->e($words[0]),
            $this->e($words[1] ?? ''),
        );

        return sprintf('<img src="data:image/svg+xml;base64,%s" style="width:28mm;height:28mm">', base64_encode($svg));
    }

    private function css(string $dark, string $accent): string
    {
        return '@page{size:A4;margin:0}body{margin:0;font-family:Helvetica,Arial,sans-serif;color:#111;font-size:10pt}table{border-collapse:collapse}td,th{padding:0}';
    }

    private function wrap(string $css, string $bodyStyle, string $inner): string
    {
        return sprintf('<!doctype html><html><head><meta charset="utf-8"><style>%s</style></head><body><div style="width:210mm;height:297mm;position:relative;%s">%s</div></body></html>', $css, $bodyStyle, $inner);
    }

    /**
     * @param array<string, string> $s
     */
    private function orgLines(array $s): string
    {
        return implode("\n", array_filter([$s['address'], $s['tel'], $s['email'], $s['website']]));
    }

    /**
     * @param array<string, string> $s
     */
    private function orgLinesInline(array $s): string
    {
        return implode('  |  ', array_filter([str_replace("\n", ', ', $s['address']), $s['website']]));
    }

    private function qr(string $url, int $mm): string
    {
        if ('' === $url) {
            return '';
        }

        $png = new Builder(writer: new PngWriter(), data: $url, size: 220, margin: 0)->build()->getString();

        return sprintf('<img src="data:image/png;base64,%s" style="width:%dmm;height:%dmm">', base64_encode($png), $mm, $mm);
    }

    private function colour(string $value, string $fallback): string
    {
        return 1 === preg_match('/^#[0-9a-fA-F]{6}$/', $value) ? $value : $fallback;
    }

    private function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES);
    }

    /**
     * @param array<string, string> $values
     */
    private function fill(string $text, array $values): string
    {
        return $this->e((string) preg_replace_callback('/\{\{(\w+)\}\}/', static fn (array $m): string => $values[$m[1]] ?? '', $text));
    }
}
