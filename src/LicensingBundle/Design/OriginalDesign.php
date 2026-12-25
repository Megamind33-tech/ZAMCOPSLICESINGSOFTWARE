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
use function base64_encode;
use function count;
use function file_get_contents;

/**
 * The licence and receipts as ZAMCOPS prints them, as the parts they are made of. It is what every document
 * starts with.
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
        $orange = $s['accent_colour'];
        $black = '#111111';

        // The artwork of the office's own licence, without the signatures: those are not for the code to hold.
        $this->images['frame'] = 'data:image/jpeg;base64,' . base64_encode((string) file_get_contents(__DIR__ . '/../Resources/design/licence-frame.jpg'));
        $this->image('frame', 8, 5, 194, 287, locked: true);

        $this->text($s['title'], 20, 79, 170, 14, 30, $s['primary_colour'], 'center', font: 'freeserif');
        $this->text('{{client}}', 18, 130, 174, 12, 22, $orange, 'center', font: 'freeserif', bold: true);
        // Wording of the office's own; its licence has none.
        $this->text($s['body'], 24, 142, 162, 11, 9.5, $black, 'center', font: 'freeserif', italic: true);
        $this->text('Fee Paid: {{fee_paid}}', 18, 154, 174, 7, 14, $black, 'center', font: 'freeserif', bold: true);
        $this->text('Valid from: {{valid_from}} to: {{valid_until}}', 18, 165, 174, 7, 14, $black, 'center', font: 'freeserif', bold: true);
        $this->text('License No. {{number}}', 18, 176, 174, 6, 12, $black, 'center', font: 'freeserif');

        $this->shape(92.5, 186, 25, 25, fill: '#ffffff');
        $this->elements[] = $this->place('qr', 94, 187.5, 22, 22);
        $this->shape(45, 211.5, 120, 8.5, fill: '#ffffff', radius: 2);
        $this->text("Scan to verify. Code: {{verification_code}}\n{{office_name}}, {{office_address_line}}", 35, 212, 140, 8, 7.5, '#475569', 'center');

        // Above the line of the General Manager
        if (isset($this->images['signature'])) {
            $this->image('signature', 38, 233, 40, 15);
        }
    }

    private function receipt(): void
    {
        $s = $this->settings;
        $black = $s['primary_colour'];
        $partial = DocumentKind::PartialReceipt === $this->kind;
        $height = $partial ? 206 : 152;

        $this->shape(9, 9, 192, $height, stroke: '#222222', thickness: 0.5, radius: 2);
        $this->image('logo', 13, 13, 68, 15.8);

        $this->text($s['title'], 10, 38, 190, 12, 26, $black, 'center', font: 'freeserif', bold: true);
        $this->text("{{office_address}}\nTelefax: {{office_tel}}\nE-mail: {{office_email}}", 13, 54, 100, 28, 11.5, $black, font: 'freeserif', leading: 1.35);
        $this->text('No:', 128, 54, 30, 5, 11.5, $black, 'right', font: 'freeserif');
        $this->text('{{number}}', 160, 54, 37, 5, 11.5, $s['accent_colour'], font: 'freeserif');
        $this->shape(13, 83, 184, 0.6, fill: '#333333');

        $this->text('Received from:', 13, 86, 30, 5, 11.5, $black, font: 'freeserif');
        $this->text('{{client}}', 43, 86, 154, 5, 11.5, $black, font: 'freeserif', bold: true);
        $this->text('Date: {{date}}', 13, 95, 184, 5, 11, $black, font: 'freeserif');
        $this->text('For the purpose of: PAYMENT FOR COPYRIGHT LICENSE OF PUBLIC PERFORMANCE', 13, 104, 184, 5, 11.5, $black, font: 'freeserif');
        $this->text('{{description}}', 13, 111, 184, 14, 9.5, '#475569', font: 'freeserif');
        $this->text('Amount: {{amount}}', 13, 128, 90, 6, 12.5, $black, font: 'freeserif', bold: true);

        if ($partial) {
            $this->block('part_payment', 13, 138, 184, 14, '#92400e', '#f59e0b', 9);
            $this->block('totals', 13, 155, 100, 38, '#111111', '#b84600', 10);
        }

        $foot = $partial ? 188 : 134;
        $this->elements[] = $this->place('qr', 176, $foot, 20, 20);
        $this->text($s['footer'] . "\n{{office_name}} verification code: {{verification_code}}", 13, $foot + 10, 155, 12, 7.5, '#64748b');

        if (isset($this->images['signature'])) {
            $this->image('signature', 122, $foot - 8, 40, 13);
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

    private function image(string $src, float $x, float $y, float $w, float $h, bool $locked = false): void
    {
        $this->elements[] = ['locked' => $locked] + $this->place('image', $x, $y, $w, $h) + ['src' => $src, 'opacity' => 1.0];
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
