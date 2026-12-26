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

use SolidInvoice\SettingsBundle\SystemConfig;
use function explode;

/**
 * The signatures printed on a licence, as uploaded in the settings. They are never part of the code.
 */
final readonly class Signatures
{
    final public const string PREFIX = 'licensing/signatures/';

    /** The setting of each, by the name a design knows its picture by */
    private const array SETTINGS = [
        'signaturegm' => self::PREFIX . 'general_manager',
        'signaturepacra' => self::PREFIX . 'pacra_copyright_administrator',
    ];

    public function __construct(
        private SystemConfig $config,
    ) {
    }

    /**
     * @return array<string, string> data URIs of those that were uploaded
     */
    public function pictures(): array
    {
        $pictures = [];

        foreach (self::SETTINGS as $name => $setting) {
            [$type, $data] = explode('|', (string) $this->config->get($setting), 2) + [1 => ''];

            if ('' !== $data) {
                $pictures[$name] = 'data:image/' . ('jpg' === $type ? 'jpeg' : $type) . ';base64,' . $data;
            }
        }

        return $pictures;
    }
}
