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

namespace SolidInvoice\LicensingBundle\Service;

use Brick\Math\BigInteger;
use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\FinanceBundle\Entity\PaymentAllocation;
use SolidInvoice\FinanceBundle\Entity\PaymentVerification;
use SolidInvoice\FinanceBundle\Entity\ReversalRequest;
use SolidInvoice\FinanceBundle\Service\AllocationLedger;
use SolidInvoice\FinanceBundle\Service\ReceiptIssuer;
use SolidInvoice\FinanceBundle\Service\ReversalDesk;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\PaymentBundle\Entity\Payment;
use Symfony\Bundle\SecurityBundle\Security;
use function array_filter;
use function array_values;

/**
 * What the payment page shows, and offers the signed-in person, about using and reversing a payment.
 */
final readonly class PaymentCorrections
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private AllocationLedger $ledger,
        private ReceiptIssuer $receipts,
        private ReversalDesk $desk,
        private CurrentActor $actor,
        private Security $security,
    ) {
    }

    /**
     * @return array{left: BigInteger, invoices: list<Invoice>, allocations: list<array{allocation: PaymentAllocation, amount: BigInteger}>, receiptDue: bool, parts: list<array{allocation: ?PaymentAllocation, amount: BigInteger}>, requests: list<ReversalRequest>, mayDecide: bool}
     */
    public function of(Payment $payment, ?PaymentVerification $verification): array
    {
        $parts = $this->desk->parts($payment);
        $left = $verification instanceof PaymentVerification && ! $payment->getInvoice() instanceof Invoice ? $this->ledger->unallocated($payment) : BigInteger::zero();
        $requests = $this->entityManager->getRepository(ReversalRequest::class)->findBy(['payment' => $payment], ['id' => 'ASC']);
        $pending = array_filter($requests, static fn (ReversalRequest $request): bool => $request->isPending());

        /** @var list<array{allocation: PaymentAllocation, amount: BigInteger}> $allocations */
        $allocations = array_values(array_filter($parts, static fn (array $part): bool => $part['allocation'] instanceof PaymentAllocation));

        return [
            'left' => $left,
            'invoices' => $left->isPositive() ? $this->openInvoices($payment) : [],
            'allocations' => $allocations,
            'receiptDue' => $this->receipts->isDue($payment),
            'parts' => $parts,
            'requests' => array_values($requests),
            'mayDecide' => $this->security->isGranted(StaffRole::Approver->value) && [] === array_filter($pending, fn (ReversalRequest $request): bool => $request->getRequestedBy()->id === $this->actor->get()->id),
        ];
    }

    /**
     * @return list<Invoice>
     */
    private function openInvoices(Payment $payment): array
    {
        $invoices = $this->entityManager->getRepository(Invoice::class)->findBy(['client' => $payment->getClient(), 'status' => [InvoiceStatus::Pending, InvoiceStatus::Overdue]], ['invoiceDate' => 'ASC']);

        return array_values(array_filter($invoices, static fn (Invoice $invoice): bool => $invoice->getCurrency()->getCode() === $payment->getCurrencyCode() && $invoice->getBalance()->isPositive()));
    }
}
