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

namespace SolidInvoice\LicensingBundle\Enum;

use SolidInvoice\CoreBundle\Enum\HasStatusLabel;
use SolidInvoice\CoreBundle\Enum\StatusVariant;

enum LicenceStatus: string implements HasStatusLabel
{
    case Active = 'active';
    case Suspended = 'suspended';
    case Revoked = 'revoked';
    case Expired = 'expired';
    case Renewed = 'renewed';

    public function getLabel(): string
    {
        return 'status.' . $this->value;
    }

    public function getVariant(): StatusVariant
    {
        return match ($this) {
            self::Active => StatusVariant::Success,
            self::Suspended => StatusVariant::Warning,
            self::Revoked => StatusVariant::Danger,
            self::Expired => StatusVariant::Neutral,
            self::Renewed => StatusVariant::Info,
        };
    }
}
