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

enum ApplicationStatus: string implements HasStatusLabel
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case Assessed = 'assessed';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Issued = 'issued';
    case Withdrawn = 'withdrawn';

    public function getLabel(): string
    {
        return 'status.' . $this->value;
    }

    public function getVariant(): StatusVariant
    {
        return match ($this) {
            self::Draft => StatusVariant::Neutral,
            self::Submitted => StatusVariant::Info,
            self::Assessed => StatusVariant::Info,
            self::Approved => StatusVariant::Success,
            self::Rejected => StatusVariant::Danger,
            self::Issued => StatusVariant::Success,
            self::Withdrawn => StatusVariant::Neutral,
        };
    }
}
