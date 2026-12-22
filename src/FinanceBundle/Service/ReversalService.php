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
use SolidInvoice\FinanceBundle\Entity\Reversal;
use SolidInvoice\FinanceBundle\Exception\FinanceException;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidInvoice\PaymentBundle\Exception\PaymentConflictException;
use SolidInvoice\PaymentBundle\Manager\ManualPaymentManager;
use function sprintf;
use function trim;

/**
 * Takes money back out of a verified payment without ever editing or deleting it. The request
 * and the approval must come from two different people.
 */
final readonly class ReversalService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private FinanceTransaction $transaction,
        private SequenceGenerator $sequences,
        private AllocationLedger $ledger,
        private InvoiceSettlement $settlement,
        private CreditRepository $creditRepository,
        private ManualPaymentManager $payments,
        private SeparationOfDuties $separationOfDuties,
        private AuditTrail $audit,
        private ClockInterface $clock,
        private string $reversalPrefix = 'ZAM-REV',
    ) {
    }

    /**
     * @param PaymentAllocation|null $allocation the allocation to reverse, or null to reverse what is not allocated: credit, or the whole of a payment recorded on an invoice
     */
    public function reverse(Payment $payment, ?PaymentAllocation $allocation, BigInteger $amount, string $reason, Actor $requestedBy, Actor $approvedBy, string $idempotencyKey): Reversal
    {
        $this->separationOfDuties->assertDifferent($requestedBy, $approvedBy, 'a payment reversal');

        return $this->transaction->run(function () use ($payment, $allocation, $amount, $reason, $requestedBy, $approvedBy, $idempotencyKey): Reversal {
            $this->entityManager->refresh($payment, LockMode::PESSIMISTIC_WRITE);

            $repeat = $this->entityManager->getRepository(Reversal::class)->findOneBy(['idempotencyKey' => $idempotencyKey]);

            if ($repeat instanceof Reversal) {
                if ($repeat->getPayment() !== $payment || $repeat->getAllocation() !== $allocation || ! $repeat->getAmount()->isEqualTo($amount)) {
                    throw FinanceException::because('That idempotency key was already used for a different reversal.');
                }

                return $repeat;
            }

            $this->assertReversible($payment, $allocation, $amount, $reason);

            $number = sprintf('%s-%06d', $this->reversalPrefix, $this->sequences->next(SequenceGenerator::REVERSAL));

            $reversal = new Reversal(
                $number,
                $payment,
                $allocation,
                $amount,
                (string) $payment->getCurrencyCode(),
                trim($reason),
                $idempotencyKey,
                $requestedBy->id,
                $requestedBy->label,
                $approvedBy->id,
                $approvedBy->label,
                DateTimeImmutable::createFromInterface($this->clock->now()),
            );

            $this->entityManager->persist($reversal);
            $this->entityManager->flush();

            if ($allocation instanceof PaymentAllocation) {
                $this->settlement->refresh($allocation->getInvoice());
            } elseif ($payment->getInvoice() instanceof Invoice && $payment->getStatus() === PaymentStatus::Captured) {
                $this->takeOffInvoice($payment);
            } else {
                $this->takeFromCredit($payment, $amount);
            }

            // Nothing of it is left, so it no longer counts as money received.
            if ($this->ledger->held($payment)->isZero()) {
                $payment->setStatus(PaymentStatus::Refunded);
                $this->entityManager->flush();
            }

            $this->audit->record('payment.reversed', 'payment', (string) $payment->getId(), $approvedBy, [
                'reversal' => $number,
                'allocation' => $allocation?->getId()?->toBase58(),
                'amount' => (string) $amount,
                'requested_by' => $requestedBy->id,
                'reason' => trim($reason),
            ]);

            return $reversal;
        });
    }

    private function assertReversible(Payment $payment, ?PaymentAllocation $allocation, BigInteger $amount, string $reason): void
    {
        if (! $this->entityManager->getRepository(PaymentVerification::class)->findOneBy(['payment' => $payment]) instanceof PaymentVerification) {
            throw FinanceException::because('Only a verified payment can be reversed.');
        }

        if (trim($reason) === '') {
            throw FinanceException::because('A reversal needs a written reason.');
        }

        if (! $amount->isPositive()) {
            throw FinanceException::because('A reversal must be for a positive amount.');
        }

        if ($allocation instanceof PaymentAllocation) {
            if ($allocation->getPayment() !== $payment) {
                throw FinanceException::because('That allocation does not belong to this payment.');
            }

            $available = $this->ledger->remainingOnAllocation($allocation);
        } else {
            $available = $this->ledger->unallocated($payment);
        }

        if ($amount->isGreaterThan($available)) {
            throw FinanceException::because(sprintf('Only %s can still be reversed, so %s is too much.', $available, $amount));
        }

        if ($payment->getInvoice() instanceof Invoice && ! $amount->isEqualTo($available)) {
            throw FinanceException::because('A payment recorded on an invoice is reversed as a whole. Record the correct one again afterwards.');
        }
    }

    private function takeOffInvoice(Payment $payment): void
    {
        try {
            $this->payments->refund($payment);
        } catch (PaymentConflictException $e) {
            throw FinanceException::because($e->getMessage());
        }
    }

    private function takeFromCredit(Payment $payment, BigInteger $amount): void
    {
        $client = $payment->getClient();
        \assert($client !== null);
        $this->entityManager->refresh($client->getCredit(), LockMode::PESSIMISTIC_WRITE);

        if ($client->getCredit()->getValue()->isLessThan($amount)) {
            throw FinanceException::because('The client has already used this money as credit, so it cannot be reversed.');
        }

        $this->creditRepository->deductCredit($client, $amount);
    }
}
