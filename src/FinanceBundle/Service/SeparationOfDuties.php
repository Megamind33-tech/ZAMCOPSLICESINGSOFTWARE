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

namespace SolidInvoice\FinanceBundle\Service;

use SolidInvoice\FinanceBundle\Exception\FinanceException;
use function sprintf;

/**
 * The same person cannot both ask for and approve a sensitive financial action.
 */
final class SeparationOfDuties
{
    public function assertDifferent(Actor $first, Actor $second, string $action): void
    {
        if ($first->id === $second->id) {
            throw FinanceException::because(sprintf('Separation of duties: the person who requested "%s" cannot also approve it.', $action));
        }
    }
}
