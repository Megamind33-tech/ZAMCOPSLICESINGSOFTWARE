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
use SolidInvoice\FinanceBundle\Entity\PaymentAllocation;
use SolidInvoice\FinanceBundle\Repository\PaymentVerificationRepository;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\LicensingBundle\Entity\IssuedDocument;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Enum\ApplicationStatus;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Repository\PaymentMethodRepository;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Attribute\AsTwigFunction;
use function in_array;

/**
 * What a client who has paid still has to do, or wait for, before they get their licence.
 *
 * @phpstan-type Next array{step: 'pay'|'wait'|'coming', left: BigInteger, invoice: Invoice, link: string}
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\AutomaticLicenceTest
 */
final readonly class LicenceProgress
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private PaymentVerificationRepository $verifications,
        private PaymentMethodRepository $paymentMethods,
        private UrlGeneratorInterface $router,
    ) {
    }

    /**
     * @return Next|null null when no licence follows
     */
    #[AsTwigFunction('licence_next')]
    public function next(Invoice | IssuedDocument $subject): ?array
    {
        $next = null;

        foreach ($subject instanceof Invoice ? [$subject] : $this->invoices($subject->getReceipt()?->getPayment()) as $invoice) {
            $next = $this->of($invoice);

            // One payment can be for several licences. What is left to pay comes first.
            if ('pay' === ($next['step'] ?? null)) {
                break;
            }
        }

        return $next;
    }

    /**
     * @return Next|null
     */
    private function of(Invoice $invoice): ?array
    {
        $application = $this->entityManager->getRepository(LicenceApplication::class)->findOneBy(['invoice' => $invoice]);

        if (! $application instanceof LicenceApplication || ! in_array($application->getStatus(), [ApplicationStatus::Assessed, ApplicationStatus::Approved, ApplicationStatus::Issued], true)) {
            return null;
        }

        $left = $invoice->getBalance()->toBigInteger();
        $isOpen = in_array($invoice->getStatus(), [InvoiceStatus::Pending, InvoiceStatus::Overdue], true);

        return [
            'step' => match (true) {
                $isOpen && $left->isPositive() => 'pay',
                ApplicationStatus::Assessed === $application->getStatus(), [] !== $this->verifications->findUnconfirmedPayments($invoice) => 'wait',
                default => 'coming',
            },
            'left' => $left,
            'invoice' => $invoice,
            // Without mobile money, the invoice itself says where to pay.
            'link' => $this->router->generate($this->paymentMethods->getTotalMethodsConfigured(false) > 0 ? '_payments_create' : '_view_invoice_external', ['uuid' => $invoice->getUuid()], UrlGeneratorInterface::ABSOLUTE_URL),
        ];
    }

    /**
     * @return list<Invoice>
     */
    private function invoices(?Payment $payment): array
    {
        if (! $payment instanceof Payment) {
            return [];
        }

        if ($payment->getInvoice() instanceof Invoice) {
            return [$payment->getInvoice()];
        }

        $invoices = [];

        foreach ($this->entityManager->getRepository(PaymentAllocation::class)->findBy(['payment' => $payment]) as $allocation) {
            $invoices[] = $allocation->getInvoice();
        }

        return $invoices;
    }
}
