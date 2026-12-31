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

use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\FinanceBundle\Entity\PaymentAllocation;
use SolidInvoice\FinanceBundle\Event\ReceiptIssued;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Message\IssueLicence;
use SolidInvoice\LicensingBundle\Message\LicensePaidInvoice;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Workflow\Event\CompletedEvent;
use function array_map;

/**
 * Has the licence issued as soon as it can be. Whether it can be is decided by {@see LicensingWorkflow::issueWhenReady()}.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\AutomaticLicenceTest
 */
final readonly class LicenceAutomation
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
    ) {
    }

    /** After the receipt itself is on its way to the client. */
    #[AsEventListener(priority: -10)]
    public function onReceiptIssued(ReceiptIssued $event): void
    {
        $payment = $event->receipt->getPayment();
        $direct = $payment->getInvoice();

        $this->consider(...($direct instanceof Invoice ? [$direct] : array_map(
            static fn (PaymentAllocation $allocation): Invoice => $allocation->getInvoice(),
            $this->entityManager->getRepository(PaymentAllocation::class)->findBy(['payment' => $payment]),
        )));
    }

    /** An invoice can also be settled with money that was receipted before. */
    #[AsEventListener('workflow.invoice.completed.pay')]
    public function onInvoicePaid(CompletedEvent $event): void
    {
        $invoice = $event->getSubject();

        if ($invoice instanceof Invoice) {
            $this->consider($invoice);
        }
    }

    public function queue(LicenceApplication $application): void
    {
        $this->bus->dispatch(new IssueLicence($application->getId(), $application->getCompany()->getId()));
    }

    private function consider(Invoice ...$invoices): void
    {
        foreach ($invoices as $invoice) {
            // The invoice of a chain is for several shops, and each of them gets its own licence.
            $applications = $this->entityManager->getRepository(LicenceApplication::class)->findBy(['invoice' => $invoice], ['number' => 'ASC']);

            foreach ($applications as $application) {
                $this->queue($application);
            }

            if ([] === $applications) {
                $this->bus->dispatch(new LicensePaidInvoice($invoice->getId(), $invoice->getCompany()->getId()));
            }
        }
    }
}
