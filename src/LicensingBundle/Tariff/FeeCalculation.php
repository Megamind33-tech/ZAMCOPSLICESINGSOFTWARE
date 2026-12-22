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

namespace SolidInvoice\LicensingBundle\Tariff;

use Brick\Math\BigInteger;

/**
 * A fee and how it was reached. The amounts of the lines always add up to the total.
 */
final readonly class FeeCalculation
{
    /**
     * @param array<string, bool|int|string>                             $answers  only those that were asked
     * @param list<array{label: string, detail: string, amount: string}> $lines    amounts in minor units
     */
    public function __construct(
        public BigInteger $total,
        public int $units,
        public array $answers,
        public array $lines,
    ) {
    }
}
