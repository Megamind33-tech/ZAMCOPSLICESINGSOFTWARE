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
use SolidInvoice\FinanceBundle\Entity\PaymentAllocation;
use SolidInvoice\FinanceBundle\Entity\PaymentVerification;
use SolidInvoice\FinanceBundle\Entity\ReversalRequest;
use SolidInvoice\FinanceBundle\Enum\ReversalRequestStatus;
use SolidInvoice\FinanceBundle\Exception\FinanceException;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidInvoice\PaymentBundle\Exception\PaymentConflictException;
use SolidInvoice\PaymentBundle\Manager\ManualPaymentManager;
use function array_filter;
use function array_values;
use function trim;

/**
 * Takes in requests to reverse a payment, and carries them out once somebody else approves.
 *
 * A confirmed payment gets a numbered reversal. One that nobody confirmed never counted as money
 * received, so it is only marked as cancelled.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\PaymentCorrectionTest
 */
final readonly class ReversalDesk
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private FinanceTransaction $transaction,
        private AllocationLedger $ledger,
        private ReversalService $reversals,
        private ManualPaymentManager $payments,
        private SeparationOfDuties $separationOfDuties,
        private AuditTrail $audit,
        private ClockInterface $clock,
    ) {
    }

    /**
     * What can still be reversed, each part as a whole: what is not allocated (a payment recorded on
     * an invoice is always this one part), and what is left of each allocation.
     *
     * @return list<array{allocation: ?PaymentAllocation, amount: BigInteger}>
     */
    public function parts(Payment $payment): array
    {
        if (! $this->isReversible($payment)) {
            return [];
        }

        $parts = [['allocation' => null, 'amount' => $this->ledger->unallocated($payment)]];

        foreach ($this->entityManager->getRepository(PaymentAllocation::class)->findBy(['payment' => $payment], ['id' => 'ASC']) as $allocation) {
            $parts[] = ['allocation' => $allocation, 'amount' => $this->ledger->remainingOnAllocation($allocation)];
        }

        return array_values(array_filter($parts, static fn (array $part): bool => $part['amount']->isPositive()));
    }

    /**
     * @param PaymentAllocation|null $allocation the part to reverse, see {@see parts()}
     */
    public function request(Payment $payment, ?PaymentAllocation $allocation, string $reason, Actor $by): ReversalRequest
    {
        return $this->transaction->run(function () use ($payment, $allocation, $reason, $by): ReversalRequest {
            $this->entityManager->refresh($payment, LockMode::PESSIMISTIC_WRITE);
            $reason = trim($reason);

            if ('' === $reason) {
                throw FinanceException::because('A reversal needs a written reason.');
            }

            if ($this->entityManager->getRepository(ReversalRequest::class)->findOneBy(['payment' => $payment, 'status' => ReversalRequestStatus::Pending]) instanceof ReversalRequest) {
                throw FinanceException::because('A reversal of this payment is already waiting for approval.');
            }

            $request = new ReversalRequest($payment, $allocation, $this->amountOf($payment, $allocation), $reason, $by, $this->now());
            $this->entityManager->persist($request);
            $this->entityManager->flush();
            $this->record('payment.reversal_requested', $request, $by);

            return $request;
        });
    }

    public function approve(ReversalRequest $request, Actor $by): void
    {
        $this->separationOfDuties->assertDifferent($request->getRequestedBy(), $by, 'a payment reversal');

        $this->transaction->run(function () use ($request, $by): void {
            $payment = $request->getPayment();
            $this->entityManager->refresh($payment, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($request, LockMode::PESSIMISTIC_WRITE);
            $request->decide(ReversalRequestStatus::Approved, $by, $this->now());

            if (! $request->getAmount()->isEqualTo($this->amountOf($payment, $request->getAllocation()))) {
                throw FinanceException::because('The payment has been used since this was asked for. Refuse the request, and ask for it again.');
            }

            if ($this->isVerified($payment)) {
                $this->reversals->reverse($payment, $request->getAllocation(), $request->getAmount(), $request->getReason(), $request->getRequestedBy(), $by, 'request-' . $request->getId()?->toBase58());
            } else {
                $this->cancel($payment);
            }

            $this->entityManager->flush();
            $this->record('payment.reversal_approved', $request, $by);
        });
    }

    public function refuse(ReversalRequest $request, Actor $by): void
    {
        $this->transaction->run(function () use ($request, $by): void {
            $this->entityManager->refresh($request, LockMode::PESSIMISTIC_WRITE);
            $request->decide(ReversalRequestStatus::Refused, $by, $this->now());
            $this->entityManager->flush();
            $this->record('payment.reversal_refused', $request, $by);
        });
    }

    private function amountOf(Payment $payment, ?PaymentAllocation $allocation): BigInteger
    {
        foreach ($this->parts($payment) as $part) {
            if ($part['allocation'] === $allocation) {
                return $part['amount'];
            }
        }

        throw FinanceException::because('There is nothing left of this payment to reverse.');
    }

    private function isReversible(Payment $payment): bool
    {
        // Credit is what the payments on a cancelled invoice become.
        return PaymentStatus::Captured === $payment->getStatus() || (PaymentStatus::Credit === $payment->getStatus() && $this->isVerified($payment));
    }

    private function isVerified(Payment $payment): bool
    {
        return $this->entityManager->getRepository(PaymentVerification::class)->findOneBy(['payment' => $payment]) instanceof PaymentVerification;
    }

    private function cancel(Payment $payment): void
    {
        try {
            $this->payments->void($payment, atAnyAge: true);
        } catch (PaymentConflictException $e) {
            throw FinanceException::because($e->getMessage());
        }
    }

    private function record(string $action, ReversalRequest $request, Actor $by): void
    {
        $this->audit->record($action, 'payment', (string) $request->getPayment()->getId(), $by, [
            'request' => $request->getId()?->toBase58(),
            'amount' => (string) $request->getAmount(),
            'reason' => $request->getReason(),
        ]);
    }

    private function now(): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($this->clock->now());
    }
}
