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

namespace SolidInvoice\LicensingBundle\Action;

use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\ClientBundle\Repository\ClientRepository;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\FinanceBundle\Entity\PaymentAllocation;
use SolidInvoice\FinanceBundle\Exception\FinanceException;
use SolidInvoice\FinanceBundle\Service\AllocationLedger;
use SolidInvoice\FinanceBundle\Service\PaymentAllocator;
use SolidInvoice\FinanceBundle\Service\ReceiptIssuer;
use SolidInvoice\FinanceBundle\Service\ReversalDesk;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\LicensingBundle\Action\Concerns\ReportsRefusals;
use SolidInvoice\LicensingBundle\Service\CurrentActor;
use SolidInvoice\PaymentBundle\Entity\Payment;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Ulid;
use function sprintf;

/**
 * What Finance does with a payment after it was recorded, apart from confirming it.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\PaymentCorrectionTest
 */
#[IsGranted(StaffRole::Finance->value)]
final class AdvancePayment extends AbstractController
{
    use ReportsRefusals;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClientRepository $clients,
        private readonly AllocationLedger $ledger,
        private readonly PaymentAllocator $allocator,
        private readonly ReceiptIssuer $receipts,
        private readonly ReversalDesk $desk,
        private readonly CurrentActor $actor,
    ) {
    }

    public function __invoke(Request $request, Payment $payment, string $step): RedirectResponse
    {
        if (! $this->isCsrfTokenValid('licence_payment', $request->request->getString('_token'))) {
            $this->addFlash('error', 'licence.flash.invalid_csrf');
        } else {
            $this->clients->initializeArchived($payment->getClient());
            $by = $this->actor->get();

            match ($step) {
                'allocate' => $this->attempt(fn () => $this->allocate($payment, $this->find(Invoice::class, $request->request->getString('invoice'))), 'licence.flash.payment_allocated'),
                'receipt' => $this->attempt(fn () => $this->receipts->issue($payment, $by), 'licence.flash.receipt_issued'),
                'reverse' => $this->attempt(fn () => $this->desk->request($payment, $this->find(PaymentAllocation::class, $request->request->getString('allocation')), $request->request->getString('reason'), $by), 'licence.flash.reversal_requested'),
                default => throw $this->createNotFoundException(),
            };
        }

        return $this->redirectToRoute('_licensing_payment_view', ['id' => $payment->getId()?->toBase58()]);
    }

    /**
     * Uses as much of the payment as the invoice still needs.
     */
    private function allocate(Payment $payment, ?Invoice $invoice): void
    {
        if (! $invoice instanceof Invoice) {
            throw FinanceException::because('Choose an invoice.');
        }

        $left = $this->ledger->unallocated($payment);
        $needed = $this->ledger->outstandingOnInvoice($invoice);
        $amount = $left->isLessThan($needed) ? $left : $needed;

        $this->allocator->allocate($payment, $invoice, $amount, $this->actor->get(), sprintf('%s-%s-%s', $payment->getId()?->toBase58(), $invoice->getId()?->toBase58(), $left));
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T|null
     */
    private function find(string $class, string $id): ?object
    {
        if ('' === $id) {
            return null;
        }

        return (Ulid::isValid($id, Ulid::FORMAT_BASE_58) ? $this->entityManager->getRepository($class)->find(Ulid::fromBase58($id)) : null) ?? throw $this->createNotFoundException();
    }
}
