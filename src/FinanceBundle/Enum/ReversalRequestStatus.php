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

namespace SolidInvoice\FinanceBundle\Enum;

use SolidInvoice\CoreBundle\Enum\HasStatusLabel;
use SolidInvoice\CoreBundle\Enum\StatusVariant;

enum ReversalRequestStatus: string implements HasStatusLabel
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Refused = 'refused';

    public function getLabel(): string
    {
        return 'status.' . $this->value;
    }

    public function getVariant(): StatusVariant
    {
        return match ($this) {
            self::Pending => StatusVariant::Warning,
            self::Approved => StatusVariant::Success,
            self::Refused => StatusVariant::Neutral,
        };
    }
}
