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

namespace SolidInvoice\FinanceBundle\Action;

use SolidInvoice\ClientBundle\Repository\ClientRepository;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\FinanceBundle\Lenco\MobileMoney;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Opens Lenco's card window for a payment that was just written down. The card number is typed into
 * that window, which Lenco serves; it never reaches this system.
 */
final class PayByCard extends AbstractController
{
    private const string WIDGET = 'https://pay.lenco.co/js/v1/inline.js';

    private const string SANDBOX_WIDGET = 'https://pay.sandbox.lenco.co/js/v1/inline.js';

    public function __construct(
        private readonly MobileMoney $mobileMoney,
        private readonly ClientRepository $clients,
        private readonly CompanySelector $companySelector,
    ) {
    }

    public function __invoke(string $reference): Response
    {
        $payment = $this->mobileMoney->find($reference);

        if (! $payment instanceof Payment || 'card' !== ($payment->getDetails()['channel'] ?? null)) {
            throw $this->createNotFoundException();
        }

        $this->companySelector->switchCompany($payment->getCompany()->getId());
        $this->clients->initializeArchived($payment->getClient());

        $invoice = $payment->getInvoice();
        $key = $this->mobileMoney->cardKey();
        $status = $this->generateUrl('_mobile_money_status', ['reference' => $reference], UrlGeneratorInterface::ABSOLUTE_URL);

        // One window for one payment: after that the reference is spent.
        if (PaymentStatus::Pending !== $payment->getStatus() || null === $key || ! $invoice instanceof Invoice) {
            return $this->redirect($status);
        }

        $response = $this->render('@SolidInvoiceFinance/card.html.twig', [
            'invoice' => $invoice,
            'payment' => $payment,
            'widget' => ($payment->getDetails()['sandbox'] ?? '') ? self::SANDBOX_WIDGET : self::WIDGET,
            'status' => $status,
            'options' => [
                'key' => $key,
                'email' => (string) $payment->getDetails()['email'],
                'reference' => $reference,
                'amount' => (float) $this->mobileMoney->amountOf($payment),
                'currency' => MobileMoney::CURRENCY,
                'label' => $invoice->getCompany()->getName(),
                // The client pays the amount on the invoice; the office bears Lenco's fee.
                'bearer' => 'merchant',
                'channels' => ['card'],
            ],
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
