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
        $ink = '#111827';
        $grey = '#374151';

        // The office's own licence, drawn again: flowing corners, gold brackets and seal.
        $this->images['frame'] = 'data:image/jpeg;base64,' . base64_encode((string) file_get_contents(__DIR__ . '/../Resources/design/licence-frame.jpg'));
        $this->image('frame', 0, 0, 210, 297, locked: true);
        $this->image('logo', 40, 40, 130, 30.1);

        $this->text($s['title'], 15, 78, 180, 16, 34, $s['primary_colour'], 'center', font: 'freeserif', bold: true);
        $this->text('ISSUED TO', 30, 105, 150, 9, 17, $grey, 'center', font: 'freeserif', bold: true);
        $this->text('{{client}}', 18, 122, 174, 14, 25, $s['accent_colour'], 'center', font: 'freeserif', bold: true);
        // Wording of the office's own; its licence has none.
        $this->text($s['body'], 24, 138, 162, 11, 9.5, $ink, 'center', font: 'freeserif', italic: true);
        $this->text('Fee Paid: {{fee_paid}}', 18, 153, 174, 9, 17, $ink, 'center', font: 'freeserif', bold: true);
        $this->text('Valid from: {{valid_from}} to: {{valid_until}}', 18, 165, 174, 9, 17, $ink, 'center', font: 'freeserif', bold: true);
        $this->text('License No. {{number}}', 18, 177, 174, 7, 13, $ink, 'center', font: 'freeserif');

        $this->shape(90.5, 188, 29, 29, fill: '#ffffff');
        $this->elements[] = $this->place('qr', 92, 189.5, 26, 26);
        $this->shape(40, 218.5, 130, 9.5, fill: '#ffffff', radius: 2);
        $this->text("Scan to verify. Code: {{verification_code}}\n{{office_name}}, {{office_address_line}}", 35, 219, 140, 9, 7.5, $grey, 'center');

        $this->text("General Manager\nZAMCOPS", 35, 255, 50, 11, 11, $ink, 'center', font: 'freeserif', bold: true);
        $this->text("Copyright Administrator\nPACRA", 122, 255, 56, 11, 11, $ink, 'center', font: 'freeserif', bold: true);

        // Above the line of the General Manager
        if (isset($this->images['signature'])) {
            $this->image('signature', 40, 237, 40, 15);
        }
    }

    private function receipt(): void
    {
        $s = $this->settings;
        $ink = $s['primary_colour'];
        $orange = '#ff6600';
        $teal = '#0891b2';
        $partial = DocumentKind::PartialReceipt === $this->kind;
        $height = $partial ? 206 : 152;

        $this->shape(9, 9, 192, $height, stroke: $orange, thickness: 0.8, radius: 3);
        $this->shape(13, 9, 92, 2.2, fill: $orange);
        $this->shape(105, 9, 46, 2.2, fill: '#f5b932');
        $this->shape(151, 9, 46, 2.2, fill: $teal);
        $this->image('logo', 14, 15, 70, 16.2);

        $this->text($s['title'], 10, 37, 190, 13, 30, $orange, 'center', font: 'freeserif', bold: true);
        $this->text("{{office_address}}\nTelefax: {{office_tel}}\nE-mail: {{office_email}}", 14, 54, 100, 28, 11.5, $ink, font: 'freeserif', leading: 1.35);
        $this->text('No:', 128, 54, 30, 6, 13, $ink, 'right', font: 'freeserif', bold: true);
        $this->text('{{number}}', 160, 54, 37, 6, 13, $s['accent_colour'], font: 'freeserif', bold: true);
        $this->shape(14, 83, 182, 0.8, fill: $teal);

        $this->text('Received from:', 14, 87, 32, 6, 12, $ink, font: 'freeserif');
        $this->text('{{client}}', 46, 87, 150, 6, 13, $ink, font: 'freeserif', bold: true);
        $this->text('Date: {{date}}', 14, 96, 182, 6, 12, $ink, font: 'freeserif');
        $this->text('For the purpose of: PAYMENT FOR COPYRIGHT LICENSE OF PUBLIC PERFORMANCE', 14, 105, 182, 6, 11.5, $ink, font: 'freeserif');
        $this->text('{{description}}', 14, 112, 182, 13, 10, '#374151', font: 'freeserif');
        $this->shape(14, 126.5, 88, 10, fill: '#fff1e6', radius: 2);
        $this->text('Amount: {{amount}}', 17, 128.5, 84, 7, 14, $ink, font: 'freeserif', bold: true);

        if ($partial) {
            $this->block('part_payment', 14, 140, 182, 14, '#92400e', '#f59e0b', 9);
            $this->block('totals', 14, 156, 100, 38, $ink, $orange, 10);
        }

        $foot = $partial ? 188 : 134;
        $this->elements[] = $this->place('qr', 176, $foot, 20, 20);
        $this->text($s['footer'] . "\n{{office_name}} verification code: {{verification_code}}", 14, $foot + 10, 154, 12, 7.5, '#4b5563');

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
