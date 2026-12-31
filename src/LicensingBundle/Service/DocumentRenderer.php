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
use SolidInvoice\LicensingBundle\Design\Design;
use SolidInvoice\LicensingBundle\Design\OriginalDesign;
use SolidInvoice\LicensingBundle\Entity\DocumentTemplate;
use SolidInvoice\LicensingBundle\Enum\DocumentKind;
use function array_filter;
use function array_map;
use function base64_decode;
use function base64_encode;
use function explode;
use function getimagesizefromstring;
use function htmlspecialchars;
use function implode;
use function in_array;
use function min;
use function nl2br;
use function preg_match_all;
use function preg_replace_callback;
use function round;
use function rtrim;
use function sprintf;
use function sscanf;
use function str_replace;
use function strpos;
use function strtoupper;
use function strtr;
use function substr;
use function trim;

/**
 * Fills in a design and lays it out as one A4 page of HTML for the PDF.
 *
 * Every part is a block at a fixed place, in mm. Text that turns out too long for its block, such as the name
 * of a client, is made smaller by mPDF (overflow: auto), so a document is always one page. The designer in the
 * browser (assets/designer) draws the same parts the same way.
 *
 * @phpstan-import-type ImagePart from Design
 * @phpstan-import-type TextPart from Design
 * @phpstan-import-type ShapePart from Design
 */
final readonly class DocumentRenderer
{
    /** Stand for the colours of a part, so that the designer can fill in others. */
    private const string MAIN = '#main';

    private const string ACCENT = '#accent';

    /**
     * @param array<string, string> $values
     */
    public function render(DocumentTemplate $template, array $values): string
    {
        $kind = $template->getKind();
        $settings = DocumentTemplates::settingsOf($template);
        $design = self::design($template);
        $values = self::facts($settings, $values);
        $blocks = $this->blocks($kind, $values);
        $page = '';

        if ('' !== $design->background['image']) {
            $page .= $this->place(['x' => 0, 'y' => 0, 'w' => 210, 'h' => 297], $this->picture($design->images[$design->background['image']], 210, 297, $design->background['opacity']));
        }

        foreach ($design->elements as $element) {
            $page .= match ($element['type']) {
                'text' => $this->place($element, nl2br($this->e($this->fill($element['text'], $values))), $this->type($element)),
                // mPDF cuts off drawings that are very thin, and lines are.
                'shape' => 'rect' === $element['shape'] && '' === $element['stroke'] && 0.0 === $element['radius'] ? $this->bar($element) : $this->place($element, $this->picture($this->shape($element), $element['w'], $element['h'], 1)),
                'image' => '' === ($source = $this->source($element['src'], $design, $settings, $values)) ? '' : $this->image($element, $source),
                'qr' => '' === ($values['verification_url'] ?? '') ? '' : $this->place($element, $this->picture($this->qr($values['verification_url']), $element['w'], $element['w'], 1)),
                'block' => $this->place($element, strtr($blocks[$element['block']], [self::MAIN => $element['colour'], self::ACCENT => $element['accent']]), sprintf('font-size:%spt;overflow:auto;', $element['size'])),
                default => '',
            };
        }

        return sprintf('<!doctype html><html><head><meta charset="utf-8"><style>@page{size:A4;margin:0;background-color:%1$s}body{margin:0;font-family:freesans;color:#111111;background-color:%1$s}table{border-collapse:collapse}td,th{padding:0}</style></head><body>%2$s</body></html>', $design->background['colour'], $page);
    }

    /**
     * A signature that has not been uploaded yet is left off.
     *
     * @param array<string, string> $settings
     * @param array<string, string> $values
     */
    private function source(string $src, Design $design, array $settings, array $values): string
    {
        return 'logo' === $src ? $this->logo($settings) : $design->images[$src] ?? $values[$src] ?? '';
    }

    /**
     * What was designed, or else the look the documents always had.
     */
    public static function design(DocumentTemplate $template): Design
    {
        $settings = DocumentTemplates::settingsOf($template);

        return '' === $settings['design'] ? OriginalDesign::of($template->getKind(), $settings) : Design::fromJson($template->getKind(), $settings['design']);
    }

    /**
     * Everything the wording can use: what is on record, and the details of the office.
     *
     * @param array<string, string> $settings
     * @param array<string, string> $values
     *
     * @return array<string, string>
     */
    public static function facts(array $settings, array $values): array
    {
        foreach (DocumentTemplates::OFFICE as $placeholder => $setting) {
            $values[$placeholder] = $settings[$setting];
        }

        return [
            ...$values,
            'office_address_line' => str_replace("\n", ', ', $settings['address']),
            'status' => strtoupper($values['status'] ?? ''),
            // The page to type the code into; the QR code carries the full link.
            'verification_page' => str_replace('/' . ($values['verification_code'] ?? ''), '', $values['verification_url'] ?? ''),
        ];
    }

    /**
     * The parts that are lists of figures, each with `#main` and `#accent` for its colours.
     *
     * @param array<string, string> $values
     *
     * @return array<string, string>
     */
    public function blocks(DocumentKind $kind, array $values): array
    {
        return match ($kind) {
            DocumentKind::Licence => ['details' => $this->details($values)],
            DocumentKind::Receipt => ['items' => $this->items($values), 'totals' => $this->totals($values, false)],
            DocumentKind::PartialReceipt => [
                'items' => $this->items($values),
                'totals' => $this->totals($values, true),
                'part_payment' => '<table width="100%"><tr><td style="border-top:0.3mm solid #accent;color:#main;padding:2mm 0;font-weight:bold">PART PAYMENT. This is not a final receipt and is not a licence. A licence is issued only when the invoice has been paid in full.</td></tr></table>',
            ],
        };
    }

    /**
     * @param array<string, string> $settings
     */
    public function logo(array $settings): string
    {
        return '' !== $settings['logo_url'] ? $settings['logo_url'] : 'data:image/png;base64,' . BrandImage::Logo->base64();
    }

    /**
     * @param ImagePart $element
     */
    private function image(array $element, string $source): string
    {
        // A signature keeps its shape, standing centred on the bottom of its space.
        if (in_array($element['src'], ['signaturegm', 'signaturepacra'], true)) {
            $size = getimagesizefromstring((string) base64_decode(substr($source, (int) strpos($source, ',') + 1), true));

            if (false !== $size && $size[0] > 0 && $size[1] > 0) {
                $scale = min($element['w'] / $size[0], $element['h'] / $size[1]);
                [$w, $h] = [round($size[0] * $scale, 2), round($size[1] * $scale, 2)];
                $element = ['x' => $element['x'] + ($element['w'] - $w) / 2, 'y' => $element['y'] + $element['h'] - $h, 'w' => $w, 'h' => $h] + $element;
            }
        }

        return $this->place($element, $this->picture($source, $element['w'], $element['h'], $element['opacity']));
    }

    public function qr(string $url): string
    {
        return 'data:image/png;base64,' . base64_encode(new Builder(writer: new PngWriter(), data: $url, size: 220, margin: 0)->build()->getString());
    }

    /**
     * @param array<string, string> $v
     */
    private function details(array $v): string
    {
        $rows = '';

        foreach ([
            ['License No.', $v['number'] ?? '', 'License Type', $v['licence_type'] ?? ''],
            ['Issue Date', $v['issued_on'] ?? $v['valid_from'] ?? '', 'Expiry Date', $v['valid_until'] ?? ''],
            ['Contact Person', $v['contact_person'] ?? '', 'Email', $v['email'] ?? ''],
            ['Address', $v['client_address'] ?? '', 'Coverage', trim(($v['units'] ?? '') . ' ' . ($v['unit_label'] ?? ''))],
        ] as $i => $cells) {
            $rows .= sprintf('<tr style="background-color:%s">', 0 === $i % 2 ? '#f1f5f9' : '#e8eef5');

            foreach ($cells as $j => $cell) {
                $rows .= 0 === $j % 2
                    ? sprintf('<td style="width:20%%;padding:2.9mm 4mm;font-size:0.8em;color:#64748b">%s</td>', $cell)
                    : sprintf('<td style="width:30%%;padding:2.9mm 2mm;font-weight:bold;color:#main">%s</td>', $this->e($cell));
            }

            $rows .= '</tr>';
        }

        return '<table width="100%" style="line-height:1.25"><tr><td colspan="4" style="background-color:#main;color:#accent;font-size:0.9em;font-weight:bold;letter-spacing:2pt;padding:2.4mm 4mm">LICENSE DETAILS</td></tr>' . $rows . '</table>';
    }

    /**
     * @param array<string, string> $v
     */
    private function items(array $v): string
    {
        return sprintf(
            '<table width="100%%" style="line-height:1.35"><tr style="background-color:#main"><td style="width:75%%;font-size:0.8em;font-weight:bold;color:#ffffff;padding:2.2mm 4mm">DESCRIPTION</td><td style="width:25%%;font-size:0.8em;font-weight:bold;color:#ffffff;text-align:right;padding:2.2mm 4mm">TOTAL</td></tr>'
            . '<tr><td style="padding:2.5mm 4mm;vertical-align:top">%s</td><td style="padding:2.5mm 4mm;text-align:right;vertical-align:top;font-weight:bold">%s</td></tr></table>',
            nl2br($this->e($v['description'] ?? '')),
            $this->e($v['invoice_total'] ?? $v['amount'] ?? ''),
        );
    }

    /**
     * @param array<string, string> $v
     */
    private function totals(array $v, bool $partial): string
    {
        if (! $partial) {
            return sprintf('<table width="100%%"><tr style="background-color:#fff4ec"><td style="color:#main;font-weight:bold;padding:2.6mm 4mm">Amount Received</td><td style="color:#main;font-weight:bold;font-size:1.36em;text-align:right;padding:2.6mm 4mm">%s</td></tr></table>', $this->e($v['amount'] ?? ''));
        }

        $rows = '';

        foreach ([
            ['Invoice Total', $v['invoice_total'] ?? '', '#main'],
            ['Previously Paid', $v['previously_paid'] ?? '', '#main'],
            ['Amount Paid', $v['allocated'] ?? $v['amount'] ?? '', '#16a34a'],
            ['Balance Due', $v['balance'] ?? '', '#dc2626'],
            ['Held As Credit', $v['credit'] ?? '', '#main'],
        ] as [$label, $value, $colour]) {
            if ('' !== $value) {
                $rows .= sprintf('<tr><td style="padding:1.6mm 4mm;font-weight:bold;color:%1$s">%2$s</td><td style="padding:1.6mm 4mm;font-weight:bold;text-align:right;color:%1$s">%3$s</td></tr>', $colour, $label, $this->e($value));
            }
        }

        return '<table width="100%">' . $rows . '</table>';
    }

    /**
     * @param array<string, mixed> $box
     */
    private function place(array $box, string $content, string $style = ''): string
    {
        $part = sprintf('<div style="position:absolute;left:%smm;top:%smm;width:%smm;height:%smm;%s">%s</div>', $box['x'], $box['y'], $box['w'], $box['h'], $style, $content);

        // mPDF cannot turn a block, so DocumentPdf turns the paper under it.
        return 0.0 === (float) ($box['turn'] ?? 0) ? $part : sprintf('<!--turn %F %F %F-->%s<!--turned-->', $box['turn'], $box['x'] + $box['w'] / 2, $box['y'] + $box['h'] / 2, $part);
    }

    /**
     * @param TextPart $element
     */
    private function type(array $element): string
    {
        return sprintf(
            'overflow:auto;font-family:%s;font-size:%spt;line-height:%s;letter-spacing:%spt;color:%s;text-align:%s;%s%s',
            $element['font'],
            $element['size'],
            $element['leading'],
            $element['spacing'],
            $element['colour'],
            $element['align'],
            true === $element['bold'] ? 'font-weight:bold;' : '',
            true === $element['italic'] ? 'font-style:italic;' : '',
        );
    }

    /**
     * @param ShapePart $element
     */
    private function shape(array $element): string
    {
        $w = $element['w'];
        $h = $element['h'];
        $line = '' === $element['stroke'] ? 0 : min($element['thickness'], $w, $h);
        $look = sprintf(
            'fill="%s" stroke="%s" stroke-width="%s" opacity="%s"',
            '' === $element['fill'] ? 'none' : $element['fill'],
            '' === $element['stroke'] ? 'none' : $element['stroke'],
            $line,
            $element['opacity'],
        );
        $shape = 'ellipse' === $element['shape']
            ? sprintf('<ellipse cx="%s" cy="%s" rx="%s" ry="%s" %s/>', $w / 2, $h / 2, ($w - $line) / 2, ($h - $line) / 2, $look)
            : sprintf('<rect x="%1$s" y="%1$s" width="%2$s" height="%3$s" rx="%4$s" ry="%4$s" %5$s/>', $line / 2, $w - $line, $h - $line, min($element['radius'], ($w - $line) / 2, ($h - $line) / 2), $look);

        return 'data:image/svg+xml;base64,' . base64_encode(sprintf('<svg xmlns="http://www.w3.org/2000/svg" width="%1$smm" height="%2$smm" viewBox="0 0 %1$s %2$s">%3$s</svg>', $w, $h, $shape));
    }

    /**
     * @param ShapePart $element
     */
    private function bar(array $element): string
    {
        [$red, $green, $blue] = '' === $element['fill'] ? [0, 0, 0] : sscanf($element['fill'], '#%2x%2x%2x') ?? [0, 0, 0];

        return $this->place($element, '', sprintf('font-size:0;line-height:0;background-color:rgba(%d,%d,%d,%s);', $red, $green, $blue, '' === $element['fill'] ? 0 : $element['opacity']));
    }

    private function picture(string $src, float $w, float $h, float $opacity): string
    {
        return sprintf('<img src="%s" style="width:%smm;height:%smm;opacity:%s">', $this->e($src), $w, $h, $opacity);
    }

    private function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES);
    }

    /**
     * A line about something that is not there, such as an unknown payment reference, is left out.
     *
     * @param array<string, string> $values
     */
    private function fill(string $text, array $values): string
    {
        $lines = array_filter(explode("\n", $text), static fn (string $line): bool => 0 === preg_match_all('/\{\{(\w+)}}/', $line, $used)
            || '' !== implode('', array_map(static fn (string $name): string => $values[$name] ?? '', $used[1])));

        return implode("\n", array_map(static fn (string $line): string => rtrim((string) preg_replace_callback('/\{\{(\w+)}}/', static fn (array $match): string => $values[$match[1]] ?? '', $line)), $lines));
    }
}
