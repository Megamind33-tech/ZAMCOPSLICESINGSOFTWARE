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

namespace SolidInvoice\FinanceBundle\Event;

use SolidInvoice\FinanceBundle\Entity\Receipt;
use SolidInvoice\FinanceBundle\Service\Actor;

/**
 * Dispatched inside the transaction that issues the receipt: a listener that throws undoes the
 * receipt, so nothing is ever issued half-way.
 */
final readonly class ReceiptIssued
{
    public function __construct(
        public Receipt $receipt,
        public Actor $issuer,
    ) {
    }
}
