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

namespace SolidInvoice\FinanceBundle\Lenco;

/**
 * What Lenco says about money sent out of the account.
 */
final readonly class LencoTransfer
{
    public function __construct(
        public string $status,
        public ?string $lencoReference,
        public ?string $failure,
    ) {
    }
}
