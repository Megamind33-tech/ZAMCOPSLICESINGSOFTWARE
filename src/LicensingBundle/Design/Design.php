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

use const IMAGETYPE_JPEG;
use const IMAGETYPE_PNG;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use JsonException;
use SolidInvoice\LicensingBundle\Enum\DocumentKind;
use SolidInvoice\LicensingBundle\Exception\LicensingException;
use SolidInvoice\LicensingBundle\Service\DocumentTemplates;
use function array_column;
use function array_diff;
use function array_filter;
use function array_flip;
use function array_intersect;
use function array_intersect_key;
use function array_is_list;
use function array_keys;
use function base64_decode;
use function bin2hex;
use function count;
use function getimagesizefromstring;
use function imagecreatefromstring;
use function implode;
use function in_array;
use function is_array;
use function is_numeric;
use function is_string;
use function json_decode;
use function json_encode;
use function max;
use function mb_substr;
use function min;
use function preg_match;
use function preg_match_all;
use function random_bytes;
use function round;
use function sprintf;
use function str_starts_with;
use function strlen;
use function strpos;
use function substr;

/**
 * What is on the page and where. It is drawn up in the browser, so nothing in it is trusted: everything is
 * checked and brought within bounds here, and what is not known is left out.
 *
 * @phpstan-type TextPart  array{type: 'text', id: string, x: float, y: float, w: float, h: float, locked: bool, group: string, turn: float, text: string, font: string, size: float, bold: bool, italic: bool, align: string, colour: string, spacing: float, leading: float}
 * @phpstan-type ShapePart array{type: 'shape', id: string, x: float, y: float, w: float, h: float, locked: bool, group: string, turn: float, shape: string, fill: string, stroke: string, thickness: float, radius: float, opacity: float}
 * @phpstan-type ImagePart array{type: 'image', id: string, x: float, y: float, w: float, h: float, locked: bool, group: string, turn: float, src: string, opacity: float}
 * @phpstan-type QrPart    array{type: 'qr', id: string, x: float, y: float, w: float, h: float, locked: bool, group: string, turn: float}
 * @phpstan-type BlockPart array{type: 'block', id: string, x: float, y: float, w: float, h: float, locked: bool, group: string, turn: float, block: string, colour: string, accent: string, size: float}
 * @phpstan-type Element   TextPart|ShapePart|ImagePart|QrPart|BlockPart
 */
final readonly class Design
{
    /** Pictures a design does not hold itself: the logo of the office, and the signatures in the settings */
    private const array LIVE_PICTURES = ['logo', 'signaturegm', 'signaturepacra'];

    /** What the parts that are filled in for each document are called, per document. */
    public const array BLOCKS = [
        'receipt' => ['items', 'totals'],
        'partial_receipt' => ['items', 'totals', 'part_payment'],
        'licence' => ['details'],
    ];

    /** Which facts such a part prints */
    private const array SHOWS = [
        'details' => ['number', 'valid_until'],
        'items' => [],
        'totals' => ['amount', 'allocated', 'balance'],
        'part_payment' => ['part_payment'],
    ];

    private const int MAX_BYTES = 12_000_000;

    /**
     * @param array{colour: string, image: string, opacity: float} $background
     * @param list<Element>                                        $elements   from the bottom up
     * @param array<string, string>                                $images     data URIs
     */
    public function __construct(
        public array $background,
        public array $elements,
        public array $images = [],
    ) {
    }

    public static function fromJson(DocumentKind $kind, string $json): self
    {
        if (strlen($json) > self::MAX_BYTES) {
            throw LicensingException::because('The pictures in this design are too large together. Use smaller ones.');
        }

        try {
            $data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $data = null;
        }

        if (! is_array($data) || ! is_array($data['elements'] ?? null) || ! array_is_list($data['elements'])) {
            throw LicensingException::because('This design cannot be read.');
        }

        if (count($data['elements']) > 200) {
            throw LicensingException::because('A design can have 200 parts at most.');
        }

        $images = [];

        foreach (is_array($data['images'] ?? null) ? $data['images'] : [] as $key => $image) {
            if (is_string($key) && 1 === preg_match('/^[a-z0-9]{1,40}$/', $key) && is_string($image)) {
                $images[$key] = self::picture($image);
            }
        }

        $elements = [];

        foreach ($data['elements'] as $element) {
            $element = is_array($element) ? self::element($kind, $element, $images) : null;

            if (null !== $element) {
                $elements[] = $element;
            }
        }

        $background = is_array($data['background'] ?? null) ? $data['background'] : [];
        $picture = $background['image'] ?? '';

        $design = new self([
            'colour' => self::colour($background, 'colour', '#ffffff'),
            'image' => is_string($picture) && isset($images[$picture]) ? $picture : '',
            'opacity' => self::number($background, 'opacity', 1, 0.05, 1),
        ], $elements, $images);

        return new self($design->background, $elements, array_intersect_key($images, [$design->background['image'] => true] + array_flip(array_filter(array_column($elements, 'src'), is_string(...)))));
    }

    public function toJson(): string
    {
        return json_encode(['background' => $this->background, 'elements' => $this->elements, 'images' => (object) $this->images], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * A design may leave out anything but what makes the document worth something.
     *
     * @throws LicensingException
     */
    public function check(DocumentKind $kind): void
    {
        $used = [];
        $wording = [];

        foreach ($this->elements as $element) {
            if ('text' === $element['type']) {
                preg_match_all('/\{\{(.*?)}}/s', $element['text'], $matches);
                $wording = [...$wording, ...$matches[1]];
            }

            if ('block' === $element['type']) {
                $used = [...$used, ...self::SHOWS[$element['block']]];
            }

            if ('qr' === $element['type']) {
                $used[] = 'verification_code';
            }
        }

        $unknown = array_diff($wording, DocumentTemplates::placeholders($kind));

        if ([] !== $unknown) {
            throw LicensingException::because(sprintf('The wording uses {{%s}}, which this document does not have.', implode('}}, {{', $unknown)));
        }

        $used = [...$used, ...$wording];
        $needed = [
            'the document number' => ['number'],
            'the name of the client' => ['client'],
            'the QR code or the verification code' => ['verification_code'],
            ...match ($kind) {
                DocumentKind::Licence => ['the date until which it is valid' => ['valid_until']],
                DocumentKind::Receipt => ['the amount' => ['amount']],
                DocumentKind::PartialReceipt => ['the amount paid' => ['allocated'], 'the notice that this is a part payment' => ['part_payment']],
            },
        ];
        $missing = array_keys(array_filter($needed, static fn (array $facts): bool => [] === array_intersect($facts, $used)));

        if ([] !== $missing) {
            throw LicensingException::because(sprintf('The document would not show %s. Put it back before you publish.', implode(', ', $missing)));
        }
    }

    /**
     * @param array<array-key, mixed> $from
     * @param array<string, string>   $images
     *
     * @return Element|null
     */
    private static function element(DocumentKind $kind, array $from, array $images): ?array
    {
        $type = $from['type'] ?? null;
        $element = [
            'id' => self::name($from, 'id') ?: bin2hex(random_bytes(5)),
            'x' => self::number($from, 'x', 0, -300, 300),
            'y' => self::number($from, 'y', 0, -300, 400),
            'w' => self::number($from, 'w', 20, 0.1, 600),
            'h' => self::number($from, 'h', 10, 0.1, 600),
            'locked' => true === ($from['locked'] ?? false),
            'group' => self::name($from, 'group'),
            'turn' => self::number($from, 'turn', 0, -180, 180),
        ];

        $src = $from['src'] ?? null;
        $block = $from['block'] ?? null;
        $font = $from['font'] ?? null;

        return match (true) {
            'text' === $type => ['type' => 'text'] + $element + [
                'text' => mb_substr(is_string($from['text'] ?? null) ? $from['text'] : '', 0, 3000),
                'font' => is_string($font) && isset(Fonts::FAMILIES[$font]) ? $font : 'freesans',
                'size' => self::number($from, 'size', 11, 3, 200),
                'bold' => true === ($from['bold'] ?? false),
                'italic' => true === ($from['italic'] ?? false),
                'align' => in_array($from['align'] ?? null, ['left', 'center', 'right'], true) ? $from['align'] : 'left',
                'colour' => self::colour($from, 'colour', '#111111'),
                'spacing' => self::number($from, 'spacing', 0, -3, 30),
                'leading' => self::number($from, 'leading', 1.3, 0.7, 4),
            ],
            'shape' === $type => ['type' => 'shape'] + $element + [
                'shape' => 'ellipse' === ($from['shape'] ?? null) ? 'ellipse' : 'rect',
                'fill' => self::colour($from, 'fill', ''),
                'stroke' => self::colour($from, 'stroke', ''),
                'thickness' => self::number($from, 'thickness', 0.5, 0.1, 20),
                'radius' => self::number($from, 'radius', 0, 0, 100),
                'opacity' => self::number($from, 'opacity', 1, 0.05, 1),
            ],
            'image' === $type && is_string($src) && (in_array($src, self::LIVE_PICTURES, true) || isset($images[$src])) => ['type' => 'image'] + $element + [
                'src' => $src,
                'opacity' => self::number($from, 'opacity', 1, 0.05, 1),
            ],
            'qr' === $type => ['type' => 'qr', 'h' => $element['w']] + $element,
            'block' === $type && in_array($block, self::BLOCKS[$kind->value], true) => ['type' => 'block'] + $element + [
                'block' => $block,
                'colour' => self::colour($from, 'colour', '#0d0d0d'),
                'accent' => self::colour($from, 'accent', '#ff4d00'),
                'size' => self::number($from, 'size', 10, 3, 40),
            ],
            default => null,
        };
    }

    private static function picture(string $uri): string
    {
        $type = match (true) {
            str_starts_with($uri, 'data:image/png;base64,') => IMAGETYPE_PNG,
            str_starts_with($uri, 'data:image/jpeg;base64,') => IMAGETYPE_JPEG,
            default => null,
        };
        $content = null === $type ? false : base64_decode(substr($uri, (int) strpos($uri, ',') + 1), true);
        // What it says it is, is not always what it is.
        $size = false === $content ? false : @getimagesizefromstring($content);

        if (false === $content || false === $size || $size[2] !== $type || $size[0] > 4000 || $size[1] > 4000 || false === @imagecreatefromstring($content)) {
            throw LicensingException::because('A picture must be a PNG or JPEG of at most 4000 by 4000 pixels.');
        }

        return $uri;
    }

    /**
     * @param array<array-key, mixed> $from
     */
    private static function name(array $from, string $key): string
    {
        $name = $from[$key] ?? null;

        return is_string($name) && 1 === preg_match('/^[a-z0-9_]{1,40}$/', $name) ? $name : '';
    }

    /**
     * @param array<array-key, mixed> $from
     */
    private static function colour(array $from, string $key, string $default): string
    {
        $colour = $from[$key] ?? null;

        return is_string($colour) && ('' === $colour || 1 === preg_match('/^#[0-9a-fA-F]{6}$/D', $colour)) && ('' !== $colour || '' === $default) ? $colour : $default;
    }

    /**
     * @param array<array-key, mixed> $from
     */
    private static function number(array $from, string $key, float $default, float $min, float $max): float
    {
        $number = $from[$key] ?? null;

        return is_numeric($number) ? round(max($min, min($max, (float) $number)), 2) : $default;
    }
}
