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

namespace SolidInvoice\LicensingBundle\Design;

use SolidInvoice\LicensingBundle\Enum\DocumentKind;
use function count;

/**
 * The ZAMCOPS letterhead, as the parts it is made of. It is what every document starts with.
 *
 * @phpstan-import-type Element from Design
 */
final class OriginalDesign
{
    /** @var list<array<string, mixed>> */
    private array $elements = [];

    /** @var array<string, string> */
    private array $images = [];

    /**
     * @param array<string, string> $settings
     */
    private function __construct(
        private readonly DocumentKind $kind,
        private readonly array $settings,
    ) {
        if ('' !== $settings['signature_url']) {
            $this->images['signature'] = $settings['signature_url'];
        }
    }

    /**
     * @param array<string, string> $settings
     */
    public static function of(DocumentKind $kind, array $settings): Design
    {
        $self = new self($kind, $settings);
        DocumentKind::Licence === $kind ? $self->licence() : $self->receipt();

        /** @var list<Element> $elements */
        $elements = $self->elements;

        return new Design(['colour' => '#ffffff', 'image' => '', 'opacity' => 1.0], $elements, $self->images);
    }

    private function licence(): void
    {
        $s = $this->settings;
        $navy = $s['primary_colour'];
        $orange = $s['accent_colour'];
        $pale = '#fff4ec';
        $grey = '#64748b';

        $this->shape(5, 5, 200, 287, stroke: $orange, thickness: 0.5);
        $this->letterhead(10);

        $this->shape(10, 34, 190, 17, fill: $navy);
        $this->shape(10, 51, 190, 1, fill: $orange);
        $this->text($s['title'], 10, 38.5, 190, 9, 19, '#ffffff', 'center', bold: true, spacing: 4);
        $this->text('{{office_ministry}}', 10, 55.5, 190, 4, 7.5, $orange, 'center', bold: true, spacing: 1);
        $this->shape(88, 66, 34, 7, fill: $orange, radius: 3);
        $this->text('{{status}}', 88, 67.5, 34, 4.5, 9, '#ffffff', 'center', bold: true);

        $this->text('This is to certify that', 10, 82, 190, 6, 11, $grey, 'center', italic: true);
        $this->text('{{client}}', 14, 92, 182, 13, 23, $navy, 'center', bold: true);
        $this->shape(60, 107, 90, 0.8, fill: $orange);
        $this->text($s['body'], 16, 114, 178, 34, 10.5, '#334155', 'center', font: 'freeserif', italic: true, leading: 1.7);

        $this->block('details', 15, 153, 180, 50, $navy, '#ffffff', 10);

        $this->shape(15, 207, 180, 16, fill: $pale, stroke: $orange, thickness: 0.3);
        $this->text('VALID FROM', 20, 210, 70, 4, 8, $orange, bold: true);
        $this->text('{{valid_from}}', 20, 214.5, 70, 6, 12.5, $navy, bold: true);
        $this->text('LICENCE PERIOD', 70, 212.5, 70, 5, 9, $navy, 'center', bold: true, spacing: 1.5);
        $this->text('VALID TO', 120, 210, 70, 4, 8, $orange, 'right', bold: true);
        $this->text('{{valid_until}}', 120, 214.5, 70, 6, 12.5, $navy, 'right', bold: true);

        $this->elements[] = $this->place('qr', 34.5, 229, 24, 24);
        $this->text('Scan to verify', 30, 254.2, 33, 4, 7, $grey, 'center');

        $this->signature(135, 244.5, 60, $navy, '{{office_name}}');
        $this->text($s['footer'] . "\nVerify at {{verification_page}}   Code: {{verification_code}}", 14, 262, 182, 11, 8, $grey, 'center', italic: true);

        $this->shape(10, 275, 190, 1, fill: $orange);
        $this->shape(10, 276, 190, 11, fill: $navy);
        $this->text('{{office_name}}  •  Issued: {{issued_on}}  |  Ref: {{number}}', 10, 279.6, 190, 4, 8, '#ffffff', 'center');
    }

    private function receipt(): void
    {
        $s = $this->settings;
        $navy = $s['primary_colour'];
        $orange = $s['accent_colour'];
        $grey = '#64748b';
        $partial = DocumentKind::PartialReceipt === $this->kind;
        // A final receipt has no notice and no list of totals.
        $up = $partial ? 0 : 20;

        $this->letterhead(10);

        $this->shape(14, 34, 182, 16, fill: $navy);
        $this->shape(14, 50, 182, 1, fill: $orange);
        $this->text($s['title'], 19, 38, 125, 9, 19, '#ffffff', bold: true, spacing: 3);
        $this->text('{{number}}', 130, 39.5, 61, 6, 12, '#ffffff', 'right', bold: true);

        $this->text('BILLED TO', 14, 56, 100, 4.5, 8.5, $orange, bold: true, spacing: 1);
        $this->text('{{client}}', 14, 61, 120, 7, 13, $navy, bold: true);
        $this->text("{{client_contact}}\n{{client_address}}", 14, 69, 120, 15, 8.5, $grey, leading: 1.5);
        $this->text('DATE', 140, 56, 56, 4.5, 8.5, $orange, 'right', bold: true, spacing: 1);
        $this->text('{{date}}', 130, 61, 66, 6, 11, $navy, 'right', bold: true);

        if ($partial) {
            $this->block('part_payment', 14, 94, 182, 14, '#92400e', '#f59e0b', 9);
        }

        $this->block('items', 14, 115 - $up, 182, 24, $navy, $orange, 11);
        $partial ? $this->block('totals', 96, 142, 100, 38, $navy, $orange, 11) : $this->block('totals', 96, 124, 100, 14, $navy, $orange, 11);

        if ('1' === $s['show_bank_details']) {
            $this->shape(14, 181 - $up, 96, 40, fill: '#f8fafc');
            $this->shape(14, 181 - $up, 1.2, 40, fill: $orange);
            $this->text('PAYMENT INFO', 19, 184 - $up, 88, 4.5, 9, $orange, bold: true);
            $this->text("Bank: {{bank_name}} - {{bank_branch}}\nA/C Name: {{bank_account_name}}\nAccount: {{bank_account_number}}\nBranch Code: {{bank_branch_code}}   Swift: {{bank_swift}}\nTPIN: {{office_tpin}}\nRef: {{invoice_number}}", 19, 189 - $up, 88, 31, 9, '#334155', leading: 1.6);
        }

        $this->text('Payment ref: {{payment_reference}}', 116, 217 - $up, 80, 4, 8, $grey, 'right');
        $this->elements[] = $this->place('qr', 14, 228 - $up, 26, 26);
        $this->signature(123, 243 - $up, 73, $navy);
        $this->text($s['footer'] . "\nVerification code: {{verification_code}}", 14, 260 - $up, 182, 12, 8, $grey);

        $this->shape(14, 278, 182, 1, fill: $orange);
        $this->text('{{office_name}}  •  {{office_full_name}}', 14, 281, 182, 4, 8, $grey, 'center');
    }

    /**
     * The logo on the left, and who the office is on the right.
     */
    private function letterhead(float $top): void
    {
        $navy = $this->settings['primary_colour'];

        $this->image('logo', 14, $top + 1, 66, 15.3);
        $this->text('{{office_tagline}}', 14, $top + 18, 80, 4, 8, '#64748b');
        $this->text('{{office_full_name}}', 90, $top, 106, 5, 9.5, $navy, 'right', bold: true);
        $this->text("{{office_address_line}}\n{{office_tel}}  |  {{office_email}}\n{{office_website}}", 90, $top + 6, 106, 15, 8, '#475569', 'right', leading: 1.5);
    }

    private function signature(float $x, float $y, float $width, string $colour, string $below = ''): void
    {
        if (isset($this->images['signature'])) {
            $this->image('signature', $x + $width / 2 - 20, $y - 14, 40, 13);
        }

        $this->shape($x, $y, $width, 0.3, fill: $colour);
        $this->text('' !== $this->settings['signatory_name'] ? $this->settings['signatory_name'] : '{{issued_by}}', $x, $y + 1.8, $width, 5, 10, $colour, 'center', bold: true);
        $this->text($this->settings['signatory_title'], $x, $y + 6.4, $width, 4, 8, '#64748b', 'center');

        if ('' !== $below) {
            $this->text($below, $x, $y + 9.8, $width, 4, 8, $colour, 'center', bold: true);
        }
    }

    private function text(string $text, float $x, float $y, float $w, float $h, float $size, string $colour, string $align = 'left', string $font = 'freesans', bool $bold = false, bool $italic = false, float $spacing = 0, float $leading = 1.3): void
    {
        $this->elements[] = $this->place('text', $x, $y, $w, $h) + ['text' => $text, 'font' => $font, 'size' => $size, 'bold' => $bold, 'italic' => $italic, 'align' => $align, 'colour' => $colour, 'spacing' => $spacing, 'leading' => $leading];
    }

    private function shape(float $x, float $y, float $w, float $h, string $fill = '', string $stroke = '', float $thickness = 0.5, float $radius = 0): void
    {
        $this->elements[] = $this->place('shape', $x, $y, $w, $h) + ['shape' => 'rect', 'fill' => $fill, 'stroke' => $stroke, 'thickness' => $thickness, 'radius' => $radius, 'opacity' => 1.0];
    }

    private function image(string $src, float $x, float $y, float $w, float $h): void
    {
        $this->elements[] = $this->place('image', $x, $y, $w, $h) + ['src' => $src, 'opacity' => 1.0];
    }

    private function block(string $block, float $x, float $y, float $w, float $h, string $colour, string $accent, float $size): void
    {
        $this->elements[] = $this->place('block', $x, $y, $w, $h) + ['block' => $block, 'colour' => $colour, 'accent' => $accent, 'size' => $size];
    }

    /**
     * @return array<string, mixed>
     */
    private function place(string $type, float $x, float $y, float $w, float $h): array
    {
        return ['id' => 'original' . count($this->elements), 'type' => $type, 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'locked' => false, 'group' => '', 'turn' => 0.0];
    }
}
