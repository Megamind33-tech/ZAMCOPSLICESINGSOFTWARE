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

use SolidInvoice\CoreBundle\Branding\BrandImage;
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

        return new Design(['colour' => '#ffffff', 'image' => isset($self->images['watermark']) ? 'watermark' : '', 'opacity' => 1.0], $elements, $self->images);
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

        // Above the two lines. They are kept in the settings, and left off until they are there.
        $this->image(isset($this->images['signature']) ? 'signature' : 'signaturegm', 40, 237, 40, 16);
        $this->image('signaturepacra', 130, 237, 40, 16);
    }

    private function receipt(): void
    {
        $s = $this->settings;
        $ink = $s['primary_colour'];
        $partial = DocumentKind::PartialReceipt === $this->kind;
        $bottom = $partial ? 192 : 156;

        $this->images['watermark'] = 'data:image/jpeg;base64,' . BrandImage::Watermark->base64();

        // The office's own receipt: a rounded box, its logo, the number in red and one ruled line
        $this->shape(12, 12, 186, $bottom - 12, stroke: '#111111', thickness: 0.4, radius: 2);

        if ('' === $s['logo_url']) {
            $this->images['mark'] = 'data:image/png;base64,' . BrandImage::DocumentLogo->base64();
        }

        $this->image('' === $s['logo_url'] ? 'mark' : 'logo', 14.5, 14, 68, 19.5);
        $this->text($s['title'], 12, 43, 186, 12, 26, $ink, 'center', font: 'freeserif', bold: true);
        $this->text("{{office_address}}\nTelefax: {{office_tel}}\nE-mail: {{office_email}}", 15, 61, 110, 27, 12, $ink, font: 'freeserif', leading: 1.25);
        $this->text('No:', 140, 61, 20, 6, 12, $ink, 'right', font: 'freeserif');
        $this->text('{{number}}', 162, 61, 34, 6, 12, $s['accent_colour'], font: 'freeserif');
        $this->shape(15, 89, 180, 0.7, fill: '#111111');

        $this->text('Received from:', 15, 92, 32, 6, 12, $ink, font: 'freeserif');
        $this->text('{{client}}', 46, 92, 149, 6, 12, $ink, font: 'freeserif', bold: true);
        $this->text('Date: {{date}}', 15, 101, 180, 6, 12, $ink, font: 'freeserif');
        $this->text('For the purpose of: PAYMENT FOR COPYRIGHT LICENSE OF PUBLIC PERFORMANCE', 15, 110, 180, 6, 12, $ink, font: 'freeserif');
        $this->text('Licence period: {{period}}', 15, 116, 180, 6, 12, $ink, font: 'freeserif');
        $this->text('Amount: {{amount}}', 15, 125, 90, 6, 12, $ink, font: 'freeserif');

        if ($partial) {
            $this->text("Invoice Total: {{invoice_total}}\nPreviously Paid: {{previously_paid}}\nAmount Paid: {{allocated}}\nBalance Due: {{balance}}", 15, 134, 100, 26, 12, $ink, font: 'freeserif', leading: 1.25);
            $this->block('part_payment', 15, 162, 130, 12, $ink, $ink, 10);
        }

        $foot = $bottom - 22;
        $this->elements[] = $this->place('qr', 178, $foot, 16, 16);
        $this->text("{{office_name}} verification code: {{verification_code}}\n" . $s['footer'], 15, $foot + 7, 158, 10, 8, $ink, font: 'freeserif');

        if (isset($this->images['signature'])) {
            $this->image('signature', 122, $foot - 14, 40, 13);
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
