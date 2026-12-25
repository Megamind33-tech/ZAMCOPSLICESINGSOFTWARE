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
 * The look ZAMCOPS documents always had, as the parts it is made of. It is what every document starts with.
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

        return new Design(['colour' => DocumentKind::Licence === $kind ? '#fdf8ef' : '#ffffff', 'image' => '', 'opacity' => 1.0], $elements, $self->images);
    }

    private function licence(): void
    {
        $s = $this->settings;
        $navy = $s['primary_colour'];
        $gold = $s['accent_colour'];
        $pale = '#f0d080';
        $grey = '#64748b';

        $this->shape(0.7, 0.7, 208.6, 295.6, stroke: $gold, thickness: 0.5);
        $this->shape(1.8, 1.8, 206.4, 293.4, stroke: $gold, thickness: 0.4);
        $this->image('logo', 61.9, 8, 86.3, 20);

        $this->shape(2, 32.5, 206, 22.7, fill: $navy);
        $this->shape(2, 55.2, 206, 1, fill: $gold);
        $this->text('{{office_full_name}}', 10, 36, 190, 6, 12, $pale, 'center', spacing: 1.5);
        $this->text('{{office_address_line}}  |  {{office_website}}', 10, 43.2, 190, 4, 8, '#94a3b8', 'center');
        $this->text('{{office_ministry}}', 10, 48.6, 190, 4, 7, $pale, 'center', spacing: 1);

        $this->text($s['title'], 10, 63.5, 190, 10, 20, $navy, 'center', bold: true, spacing: 6);
        $this->shape(88, 76, 34, 7, fill: $gold, radius: 3);
        $this->text('{{status}}', 88, 77.5, 34, 4.5, 9, $navy, 'center', bold: true);

        $this->text('This is to certify that', 10, 90, 190, 6, 11, $grey, 'center', italic: true);
        $this->shape(9.5, 97.5, 191, 18, fill: $navy);
        $this->shape(9.5, 97.5, 1.6, 18, fill: $gold);
        $this->text('{{client}}', 14, 102, 183, 9.5, 20, '#ffffff', 'center', bold: true);
        $this->text($s['body'], 16, 120, 178, 32, 10.5, '#334155', 'center', font: 'freeserif', italic: true, leading: 1.7);

        $this->block('details', 15, 156, 180, 50, $navy, $pale, 10);

        $this->shape(15, 208.5, 180, 14, fill: $gold);
        $this->text('VALID FROM', 20, 211, 70, 4, 8, $navy, bold: true);
        $this->text('{{valid_from}}', 20, 214.8, 70, 6, 12, $navy, bold: true);
        $this->text('LICENCE PERIOD', 70, 213.5, 70, 5, 9, $navy, 'center', bold: true, spacing: 1.5);
        $this->text('VALID TO', 120, 211, 70, 4, 8, $navy, 'right', bold: true);
        $this->text('{{valid_until}}', 120, 214.8, 70, 6, 12, $navy, 'right', bold: true);

        $this->elements[] = $this->place('qr', 34.5, 229, 24, 24);
        $this->text('Scan to verify', 30, 254.2, 33, 4, 7, $grey, 'center');

        $this->signature(135, 244.5, 60, $navy, '{{office_name}}');
        $this->text($s['footer'] . "\nVerify at {{verification_page}}   Code: {{verification_code}}", 14, 262, 182, 11, 8, $grey, 'center', italic: true);

        $this->shape(0, 275.6, 210, 1, fill: $gold);
        $this->shape(0, 276.6, 210, 20.4, fill: $navy);
        $this->text('{{office_name}}  •  {{office_full_name}}', 10, 280.5, 190, 5, 9, '#ffffff', 'center', bold: true);
        $this->text('{{office_address_line}}  |  {{office_website}}', 10, 285.2, 190, 4, 8, '#ffffff', 'center');
        $this->text('Issued: {{issued_on}}  |  Ref: {{number}}', 10, 289.6, 190, 4, 8, '#94a3b8', 'center');
    }

    private function receipt(): void
    {
        $s = $this->settings;
        $dark = $s['primary_colour'];
        $accent = $s['accent_colour'];
        $grey = '#64748b';
        $partial = DocumentKind::PartialReceipt === $this->kind;
        // A final receipt has no notice and no list of totals.
        $up = $partial ? 0 : 20;

        $this->image('logo', 14, 11, 73.3, 17);
        $this->text('NO.', 130, 12, 66, 4, 9, '#1e293b', 'right', bold: true);
        $this->text('{{number}}', 110, 16, 86, 5.5, 11, '#1e293b', 'right', bold: true);
        $this->text('DATE', 130, 25, 66, 4, 9, '#1e293b', 'right', bold: true);
        $this->text('{{date}}', 110, 29, 86, 5.5, 11, '#1e293b', 'right', bold: true);

        $this->shape(0, 40, 210, 43, fill: $dark);
        $this->shape(0, 83, 100, 5, fill: $accent);
        $this->text('{{office_name}}', 13, 46, 66, 4.5, 8.5, '#ffffff', bold: true);
        $this->text("{{office_tagline}}\n{{office_address}}\n{{office_tel}}\n{{office_email}}\n{{office_website}}", 13, 50.5, 66, 28, 8.5, '#cccccc', leading: 1.5);
        $this->text('BILLED TO', 83, 46, 55, 4.5, 8.5, $accent, bold: true);
        $this->text('{{client}}', 83, 50.5, 57, 9, 8.5, '#ffffff');
        $this->text("{{client_contact}}\n{{client_address}}", 83, 59.5, 57, 18, 8.5, '#cccccc', leading: 1.5);
        $this->text($s['title'], 140, 48, 57, 28, 30, '#ffffff', 'right', bold: true, spacing: 1, leading: 1.2);

        if ($partial) {
            $this->block('part_payment', 14, 94, 182, 14, '#92400e', '#f59e0b', 9);
        }

        $this->block('items', 14, 115 - $up, 182, 24, $dark, $accent, 11);
        $partial ? $this->block('totals', 96, 142, 100, 38, $dark, $accent, 11) : $this->block('totals', 96, 124, 100, 14, $dark, $accent, 11);

        if ('1' === $s['show_bank_details']) {
            $this->text('PAYMENT INFO', 14, 184 - $up, 90, 4.5, 9, $accent, bold: true);
            $this->text("Bank: {{bank_name}} - {{bank_branch}}\nA/C Name: {{bank_account_name}}\nAccount: {{bank_account_number}}\nBranch Code: {{bank_branch_code}}   Swift: {{bank_swift}}\nTPIN: {{office_tpin}}\nRef: {{invoice_number}}", 14, 189 - $up, 90, 33, 9, '#444444', leading: 1.7);
        }

        $this->text('Payment ref: {{payment_reference}}', 116, 217 - $up, 80, 4, 8, $grey, 'right');
        $this->elements[] = $this->place('qr', 14, 228 - $up, 26, 26);
        $this->signature(123, 243 - $up, 73, '#111111');
        $this->text($s['footer'] . "\nVerification code: {{verification_code}}", 14, 260 - $up, 182, 12, 8, $grey);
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
