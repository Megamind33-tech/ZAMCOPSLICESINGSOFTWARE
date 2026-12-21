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
use DateTimeImmutable;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SolidInvoice\ClientBundle\Repository\CreditRepository;
use SolidInvoice\FinanceBundle\Entity\PaymentAllocation;
use SolidInvoice\FinanceBundle\Entity\PaymentVerification;
use SolidInvoice\FinanceBundle\Exception\FinanceException;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\PaymentBundle\Entity\Payment;
use function sprintf;

/**
 * Applies part or all of a verified payment to an invoice. The same payment can be spread over
 * many invoices; the same invoice can be settled by many payments. What is left unallocated
 * stays as the customer's credit.
 */
final readonly class PaymentAllocator
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private FinanceTransaction $transaction,
        private CreditRepository $creditRepository,
        private AllocationLedger $ledger,
        private InvoiceSettlement $settlement,
        private AuditTrail $audit,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Safe to retry: the same idempotency key returns the original allocation.
     */
    public function allocate(Payment $payment, Invoice $invoice, BigInteger $amount, Actor $actor, string $idempotencyKey): PaymentAllocation
    {
        return $this->transaction->run(function () use ($payment, $invoice, $amount, $actor, $idempotencyKey): PaymentAllocation {
            $this->entityManager->refresh($payment, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($invoice, LockMode::PESSIMISTIC_WRITE);

            $repeat = $this->entityManager->getRepository(PaymentAllocation::class)->findOneBy(['idempotencyKey' => $idempotencyKey]);

            if ($repeat instanceof PaymentAllocation) {
                if ($repeat->getPayment() !== $payment || $repeat->getInvoice() !== $invoice || ! $repeat->getAmount()->isEqualTo($amount)) {
                    throw FinanceException::because('That idempotency key was already used for a different allocation.');
                }

                return $repeat;
            }

            $this->assertAllocatable($payment, $invoice, $amount);

            $allocation = new PaymentAllocation(
                $payment,
                $invoice,
                $amount,
                (string) $payment->getCurrencyCode(),
                $idempotencyKey,
                $actor->id,
                $actor->label,
                DateTimeImmutable::createFromInterface($this->clock->now()),
            );

            $this->entityManager->persist($allocation);
            $this->entityManager->flush();

            // The money leaves the customer's unallocated credit and lands on the invoice.
            $client = $payment->getClient();
            \assert($client !== null);
            $this->creditRepository->deductCredit($client, $amount);

            $this->settlement->refresh($invoice);

            $this->audit->record('payment.allocated', 'payment', (string) $payment->getId(), $actor, [
                'allocation' => (string) $allocation->getId(),
                'invoice' => (string) $invoice->getId(),
                'amount' => (string) $amount,
                'currency' => $allocation->getCurrency(),
            ]);

            return $allocation;
        });
    }

    private function assertAllocatable(Payment $payment, Invoice $invoice, BigInteger $amount): void
    {
        if (! $this->entityManager->getRepository(PaymentVerification::class)->findOneBy(['payment' => $payment]) instanceof PaymentVerification) {
            throw FinanceException::because('Only a verified payment can be allocated.');
        }

        if ($payment->getInvoice() !== null) {
            throw FinanceException::because('This payment was recorded directly against an invoice and is already applied to it.');
        }

        if (! $amount->isPositive()) {
            throw FinanceException::because('An allocation must be for a positive amount.');
        }

        if ($payment->getClient()?->getId()?->toRfc4122() !== $invoice->getClient()?->getId()?->toRfc4122()) {
            throw FinanceException::because('A payment can only be allocated to an invoice of the same customer.');
        }

        if (strtoupper((string) $payment->getCurrencyCode()) !== $invoice->getCurrency()->getCode()) {
            throw FinanceException::because(sprintf('Currency mismatch: the payment is in %s but the invoice is in %s.', (string) $payment->getCurrencyCode(), $invoice->getCurrency()->getCode()));
        }

        if (! in_array($invoice->getStatus(), [InvoiceStatus::Pending, InvoiceStatus::Overdue], true)) {
            throw FinanceException::because(sprintf('An invoice that is "%s" cannot take a payment.', $invoice->getStatus()?->value ?? 'unknown'));
        }

        $unallocated = $this->ledger->unallocated($payment);

        if ($amount->isGreaterThan($unallocated)) {
            throw FinanceException::because(sprintf('Only %s of this payment is unallocated, so %s cannot be allocated.', $unallocated, $amount));
        }

        $outstanding = $this->ledger->outstandingOnInvoice($invoice);

        if ($amount->isGreaterThan($outstanding)) {
            throw FinanceException::because(sprintf('The invoice has %s outstanding, so %s would overpay it.', $outstanding, $amount));
        }
    }
}
