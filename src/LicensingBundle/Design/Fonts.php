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

use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use function array_filter;
use function array_map;
use function dirname;
use function in_array;

/**
 * The typefaces a design can use. The browser and the PDF get the same files, so that a line breaks in the same place in both.
 */
final class Fonts
{
    /** @var array<string, array{name: string, R: string, B?: string, I?: string, BI?: string}> */
    public const array FAMILIES = [
        'freesans' => ['name' => 'Sans', 'R' => 'FreeSans.ttf', 'B' => 'FreeSansBold.ttf', 'I' => 'FreeSansOblique.ttf', 'BI' => 'FreeSansBoldOblique.ttf'],
        'montserrat' => ['name' => 'Montserrat', 'R' => 'Montserrat_400Regular.ttf', 'B' => 'Montserrat_700Bold.ttf', 'I' => 'Montserrat_400Regular_Italic.ttf', 'BI' => 'Montserrat_700Bold_Italic.ttf'],
        'freeserif' => ['name' => 'Serif', 'R' => 'FreeSerif.ttf', 'B' => 'FreeSerifBold.ttf', 'I' => 'FreeSerifItalic.ttf', 'BI' => 'FreeSerifBoldItalic.ttf'],
        'playfair' => ['name' => 'Playfair Display', 'R' => 'PlayfairDisplay_400Regular.ttf', 'B' => 'PlayfairDisplay_700Bold.ttf', 'I' => 'PlayfairDisplay_400Regular_Italic.ttf', 'BI' => 'PlayfairDisplay_700Bold_Italic.ttf'],
        'greatvibes' => ['name' => 'Great Vibes', 'R' => 'GreatVibes_400Regular.ttf'],
        'freemono' => ['name' => 'Typewriter', 'R' => 'FreeMono.ttf', 'B' => 'FreeMonoBold.ttf', 'I' => 'FreeMonoOblique.ttf', 'BI' => 'FreeMonoBoldOblique.ttf'],
    ];

    private const string OWN = __DIR__ . '/../Resources/fonts';

    /**
     * @return array{fontDir: list<string>, fontdata: array<string, mixed>, default_font: string}
     */
    public static function forPdf(): array
    {
        $files = static fn (array $family): array => array_filter($family, static fn (string $key): bool => 'name' !== $key, ARRAY_FILTER_USE_KEY);

        return [
            'fontDir' => [...new ConfigVariables()->getDefaults()['fontDir'], self::OWN],
            'fontdata' => array_map($files, self::FAMILIES) + new FontVariables()->getDefaults()['fontdata'],
            'default_font' => 'freesans',
        ];
    }

    public static function path(string $file): ?string
    {
        foreach (self::FAMILIES as $family) {
            if ('name' !== $file && in_array($file, $family, true) && $file !== $family['name']) {
                $own = self::OWN . '/' . $file;

                return is_file($own) ? $own : dirname((string) new \ReflectionClass(ConfigVariables::class)->getFileName(), 3) . '/ttfonts/' . $file;
            }
        }

        return null;
    }
}
