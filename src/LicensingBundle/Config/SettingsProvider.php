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

namespace SolidInvoice\LicensingBundle\Config;

use SolidInvoice\CoreBundle\Form\Type\ImageUploadType;
use SolidInvoice\LicensingBundle\Service\Signatures;
use SolidInvoice\SettingsBundle\Config\ProviderInterface;
use SolidInvoice\SettingsBundle\DTO\Config;

final class SettingsProvider implements ProviderInterface
{
    /**
     * @return Config[]
     */
    public function provide(array $data): array
    {
        return [
            new Config(Signatures::PREFIX . 'general_manager', null, 'settings.description.licensing.general_manager', ImageUploadType::class),
            new Config(Signatures::PREFIX . 'pacra_copyright_administrator', null, 'settings.description.licensing.pacra', ImageUploadType::class),
        ];
    }
}
