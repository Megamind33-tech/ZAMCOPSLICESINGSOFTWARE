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
 * What Lenco says about one request for money.
 */
final readonly class LencoCollection
{
    public function __construct(
        public string $reference,
        public string $lencoReference,
        public string $status,
        /** In the main unit of the currency, e.g. "13.00". */
        public string $amount,
        public string $currency,
        public ?string $failure = null,
    ) {
    }

    public function isSuccessful(): bool
    {
        return 'successful' === $this->status;
    }

    public function isFailed(): bool
    {
        return 'failed' === $this->status;
    }
}
