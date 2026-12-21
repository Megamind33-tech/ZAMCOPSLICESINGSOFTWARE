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

use Brick\Math\BigInteger;
use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\FinanceBundle\Entity\PaymentAllocation;
use SolidInvoice\FinanceBundle\Entity\Reversal;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Repository\PaymentRepository;

/**
 * Read-only arithmetic over payments, allocations and reversals. All amounts are integer minor
 * units; nothing here ever touches a float.
 */
final readonly class AllocationLedger
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function paymentAmount(Payment $payment): BigInteger
    {
        return BigInteger::of($payment->getTotalAmount());
    }

    /** Money from this payment that has not been applied to an invoice and not been reversed. */
    public function unallocated(Payment $payment): BigInteger
    {
        return $this->paymentAmount($payment)
            ->minus($this->allocations()->grossAllocatedForPayment($payment))
            ->minus($this->reversals()->totalUnallocatedForPayment($payment));
    }

    /** Money from this payment still held, after every reversal. */
    public function held(Payment $payment): BigInteger
    {
        return $this->paymentAmount($payment)->minus($this->reversals()->totalForPayment($payment));
    }

    /** What the allocation still contributes to its invoice. */
    public function remainingOnAllocation(PaymentAllocation $allocation): BigInteger
    {
        return $allocation->getAmount()->minus($this->reversals()->totalForAllocation($allocation));
    }

    /**
     * Paid on an invoice: payments recorded directly against it, plus allocations from other
     * payments, less reversals. The repository total already includes the allocations, so
     * upstream's own balance logic and this one can never disagree.
     */
    public function paidOnInvoice(Invoice $invoice): BigInteger
    {
        $payments = $this->entityManager->getRepository(Payment::class);
        \assert($payments instanceof PaymentRepository);

        return $payments->getTotalPaidForInvoice($invoice)->toBigInteger();
    }

    public function outstandingOnInvoice(Invoice $invoice): BigInteger
    {
        $outstanding = $invoice->getTotal()->toBigInteger()->minus($this->paidOnInvoice($invoice));

        return $outstanding->isNegative() ? BigInteger::zero() : $outstanding;
    }

    private function allocations(): \SolidInvoice\FinanceBundle\Repository\PaymentAllocationRepository
    {
        $repository = $this->entityManager->getRepository(PaymentAllocation::class);
        \assert($repository instanceof \SolidInvoice\FinanceBundle\Repository\PaymentAllocationRepository);

        return $repository;
    }

    private function reversals(): \SolidInvoice\FinanceBundle\Repository\ReversalRepository
    {
        $repository = $this->entityManager->getRepository(Reversal::class);
        \assert($repository instanceof \SolidInvoice\FinanceBundle\Repository\ReversalRepository);

        return $repository;
    }
}
