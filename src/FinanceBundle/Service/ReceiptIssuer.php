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
use Psr\EventDispatcher\EventDispatcherInterface;
use SolidInvoice\FinanceBundle\Entity\PaymentAllocation;
use SolidInvoice\FinanceBundle\Entity\PaymentVerification;
use SolidInvoice\FinanceBundle\Entity\Receipt;
use SolidInvoice\FinanceBundle\Enum\ReceiptType;
use SolidInvoice\FinanceBundle\Event\ReceiptIssued;
use SolidInvoice\FinanceBundle\Exception\FinanceException;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\PaymentBundle\Entity\Payment;
use function array_map;
use function sprintf;

/**
 * Issues numbered receipts, and only for verified payments. A receipt is Full when the whole
 * payment has been applied and every invoice it touched is settled; otherwise it is Partial.
 */
final readonly class ReceiptIssuer
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private FinanceTransaction $transaction,
        private SequenceGenerator $sequences,
        private AllocationLedger $ledger,
        private AuditTrail $audit,
        private ClockInterface $clock,
        private EventDispatcherInterface $eventDispatcher,
        private string $receiptPrefix = 'ZAM-RCT',
    ) {
    }

    public function issue(Payment $payment, Actor $issuer): Receipt
    {
        return $this->transaction->run(function () use ($payment, $issuer): Receipt {
            $this->entityManager->refresh($payment, LockMode::PESSIMISTIC_WRITE);

            if (! $this->entityManager->getRepository(PaymentVerification::class)->findOneBy(['payment' => $payment]) instanceof PaymentVerification) {
                throw FinanceException::because('A final receipt cannot be issued for an unverified payment. Issue a payment acknowledgement instead.');
            }

            $held = $this->ledger->held($payment);

            if (! $held->isPositive()) {
                throw FinanceException::because('This payment has been fully reversed, so it cannot be receipted.');
            }

            $directInvoice = $payment->getInvoice();
            $allocatedTotal = $directInvoice instanceof Invoice ? $this->ledger->paymentAmount($payment) : $this->allocatedTotal($payment);
            $type = $this->typeFor($payment, $directInvoice);

            $existing = $this->entityManager->getRepository(Receipt::class)->findOneBy(['payment' => $payment, 'type' => $type, 'allocatedTotal' => $allocatedTotal]);

            if ($existing instanceof Receipt) {
                return $existing;
            }

            $number = sprintf('%s-%06d', $this->receiptPrefix, $this->sequences->next(SequenceGenerator::RECEIPT));

            $receipt = new Receipt(
                $number,
                $type,
                $payment,
                $held,
                $allocatedTotal,
                (string) $payment->getCurrencyCode(),
                $issuer->id,
                $issuer->label,
                DateTimeImmutable::createFromInterface($this->clock->now()),
            );

            $this->entityManager->persist($receipt);
            $this->entityManager->flush();

            $this->audit->record('receipt.issued', 'payment', (string) $payment->getId(), $issuer, [
                'receipt' => $number,
                'type' => $type->value,
                'amount' => (string) $held,
                'allocated' => (string) $allocatedTotal,
            ]);

            $this->eventDispatcher->dispatch(new ReceiptIssued($receipt, $issuer));

            return $receipt;
        });
    }

    /**
     * Whether a payment that was recorded without an invoice has since been used for one, which its receipts do not say yet.
     */
    public function isDue(Payment $payment): bool
    {
        if ($payment->getInvoice() instanceof Invoice || ! $this->ledger->held($payment)->isPositive()) {
            return false;
        }

        $allocatedTotal = $this->allocatedTotal($payment);

        return $allocatedTotal->isPositive() && ! $this->entityManager->getRepository(Receipt::class)->findOneBy(['payment' => $payment, 'allocatedTotal' => $allocatedTotal]) instanceof Receipt;
    }

    private function allocatedTotal(Payment $payment): BigInteger
    {
        return BigInteger::sum(BigInteger::zero(), ...array_map(
            fn (PaymentAllocation $allocation): BigInteger => $this->ledger->remainingOnAllocation($allocation),
            $this->entityManager->getRepository(PaymentAllocation::class)->findBy(['payment' => $payment]),
        ));
    }

    private function typeFor(Payment $payment, ?Invoice $directInvoice): ReceiptType
    {
        if ($directInvoice instanceof Invoice) {
            return $this->ledger->outstandingOnInvoice($directInvoice)->isZero() ? ReceiptType::Full : ReceiptType::Partial;
        }

        if (! $this->ledger->unallocated($payment)->isZero()) {
            return ReceiptType::Partial;
        }

        foreach ($this->entityManager->getRepository(PaymentAllocation::class)->findBy(['payment' => $payment]) as $allocation) {
            if (! $this->ledger->outstandingOnInvoice($allocation->getInvoice())->isZero()) {
                return ReceiptType::Partial;
            }
        }

        return ReceiptType::Full;
    }
}
