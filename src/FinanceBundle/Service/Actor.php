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

/**
 * Who did something. Stored as plain strings so a record outlives the user account.
 */
final readonly class Actor
{
    public function __construct(
        public string $id,
        public string $label,
    ) {
    }
}
