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

namespace SolidInvoice\InvoiceBundle\Manager;

use SolidInvoice\PaymentBundle\Entity\Payment;

/**
 * Receipts that are issued once, under their own number, and only for a confirmed payment. Where they
 * are used, they take the place of the receipts that ReceiptManager makes for any recorded payment.
 */
interface OfficialReceiptsInterface
{
    public function areUsed(): bool;

    /** The PDF as issued, or null when the payment has no receipt yet. */
    public function pdf(Payment $payment): ?string;

    public function number(Payment $payment): ?string;

    /** False when the payment has no receipt yet. */
    public function send(Payment $payment): bool;
}
