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
use SolidInvoice\FinanceBundle\Lenco\LencoException;
use SolidInvoice\FinanceBundle\Lenco\MobileMoney;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where the client waits while approving the payment on the phone. The reference is long and random,
 * so only whoever made the payment knows this address.
 */
final class MobileMoneyStatus extends AbstractController
{
    public function __construct(
        private readonly MobileMoney $mobileMoney,
        private readonly ClientRepository $clients,
        private readonly CompanySelector $companySelector,
    ) {
    }

    public function __invoke(string $reference): Response
    {
        $payment = $this->mobileMoney->find($reference);

        if (! $payment instanceof Payment) {
            throw $this->createNotFoundException();
        }

        $this->companySelector->switchCompany($payment->getCompany()->getId());
        $this->clients->initializeArchived($payment->getClient());

        try {
            $this->mobileMoney->refresh($payment);
        } catch (LencoException) {
            // Still unknown: the page keeps asking.
        }

        $response = $this->render('@SolidInvoiceFinance/status.html.twig', ['payment' => $payment, 'invoice' => $payment->getInvoice()]);
        $response->headers->set('Cache-Control', 'no-store, private');

        if (PaymentStatus::Pending === $payment->getStatus()) {
            $response->headers->set('Refresh', '6');
        }

        return $response;
    }
}
