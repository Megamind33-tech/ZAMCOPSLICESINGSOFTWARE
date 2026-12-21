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
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\InvoiceBundle\Model\Graph;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Workflow\Event\GuardEvent;
use Symfony\Component\Workflow\Workflow;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Keeps an invoice's balance and status in step with what has been paid and allocated to it.
 * The balance is always recomputed from the records, never adjusted by hand.
 */
final class InvoiceSettlement
{
    private bool $reopening = false;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AllocationLedger $ledger,
        private readonly WorkflowInterface $invoiceStateMachine,
        private readonly ClockInterface $clock,
    ) {
    }

    public function refresh(Invoice $invoice): void
    {
        $total = $invoice->getTotal()->toBigInteger();
        $balance = $total->minus($this->ledger->paidOnInvoice($invoice));

        if ($balance->isNegative()) {
            $balance = BigInteger::zero();
        }

        $invoice->setBalance($balance);
        $this->entityManager->flush();

        $status = $invoice->getStatus();

        if ($balance->isZero() && $status !== InvoiceStatus::Paid && $this->invoiceStateMachine->can($invoice, Graph::TRANSITION_PAY)) {
            $this->invoiceStateMachine->apply($invoice, Graph::TRANSITION_PAY);
        } elseif ($balance->isPositive() && $status === InvoiceStatus::Paid) {
            $this->reopen($invoice);
        }

        $this->entityManager->flush();
    }

    /**
     * Upstream blocks "unpay" unless a payment is being voided. Reversing an allocation is the
     * other legitimate way back to unpaid, so it unblocks the guard for its own call only.
     */
    #[AsEventListener('workflow.invoice.guard.' . Graph::TRANSITION_UNPAY, priority: -10)]
    public function allowReopenForReversal(GuardEvent $event): void
    {
        if ($this->reopening) {
            $event->setBlocked(false);
        }
    }

    private function reopen(Invoice $invoice): void
    {
        $invoice->setPaidDate(null);

        // The invoice is not newly pending or overdue as far as anyone already notified is concerned.
        $context = [Workflow::DISABLE_ENTERED_EVENT => true];

        $this->reopening = true;

        try {
            $this->invoiceStateMachine->apply($invoice, Graph::TRANSITION_UNPAY, $context);
        } finally {
            $this->reopening = false;
        }

        $due = $invoice->getDue();

        if ($due instanceof DateTimeInterface && $due->format('Y-m-d') < CarbonImmutable::instance(DateTimeImmutable::createFromInterface($this->clock->now()))->toDateString()) {
            $this->invoiceStateMachine->apply($invoice, Graph::TRANSITION_OVERDUE, $context);
        }
    }
}
