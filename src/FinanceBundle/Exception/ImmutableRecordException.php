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

use function sprintf;

final class ImmutableRecordException extends FinanceException
{
    public static function for(string $class, string $operation): self
    {
        return new self(sprintf('%s records are immutable and cannot be %s. Record a reversal instead.', $class, $operation));
    }
}
