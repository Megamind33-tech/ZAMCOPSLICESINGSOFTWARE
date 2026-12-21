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

namespace SolidInvoice\FinanceBundle\Exception;

use DomainException;

/**
 * A financial rule was broken. The message is safe to show to staff.
 */
class FinanceException extends DomainException
{
    public static function because(string $message): static
    {
        return new static($message);
    }
}
