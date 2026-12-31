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
use SolidInvoice\FinanceBundle\Entity\PaymentVerification;
use SolidInvoice\FinanceBundle\Entity\Receipt;
use SolidInvoice\FinanceBundle\Enum\VerificationMethod;
use SolidInvoice\FinanceBundle\Service\FinanceTransaction;
use SolidInvoice\FinanceBundle\Service\PaymentProofs;
use SolidInvoice\FinanceBundle\Service\PaymentVerifier;
use SolidInvoice\FinanceBundle\Service\ReceiptIssuer;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\LicensingBundle\Action\Concerns\ReportsRefusals;
use SolidInvoice\LicensingBundle\Entity\IssuedDocument;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Form\Type\ConfirmPaymentType;
use SolidInvoice\LicensingBundle\Service\CurrentActor;
use SolidInvoice\LicensingBundle\Service\PaymentCorrections;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Confirms that a recorded payment really arrived, and issues its official receipt.
 */
final class ConfirmPayment extends AbstractController
{
    use ReportsRefusals;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly FinanceTransaction $transaction,
        private readonly PaymentVerifier $verifier,
        private readonly ReceiptIssuer $receipts,
        private readonly ClientRepository $clients,
        private readonly CurrentActor $actor,
        private readonly PaymentCorrections $corrections,
        private readonly PaymentProofs $proofs,
    ) {
    }

    public function __invoke(Request $request, Payment $payment): Response
    {
        $this->clients->initializeArchived($payment->getClient());
        $verification = $this->entityManager->getRepository(PaymentVerification::class)->findOneBy(['payment' => $payment]);
        $form = null;

        if (! $verification instanceof PaymentVerification && PaymentStatus::Captured === $payment->getStatus() && $this->isGranted(StaffRole::Finance->value)) {
            $form = $this->createForm(ConfirmPaymentType::class);
            $form->handleRequest($request);

            if ($form->isSubmitted() && $form->isValid()) {
                /** @var array{method: VerificationMethod, evidence: string} $data */
                $data = $form->getData();

                // Together or not at all: a confirmed payment always has its receipt.
                $this->attempt(fn () => $this->transaction->run(function () use ($payment, $data): void {
                    $this->verifier->verify($payment, $data['method'], $data['evidence'], $this->actor->get());
                    $this->receipts->issue($payment, $this->actor->get());
                }), 'licence.flash.payment_confirmed');

                return $this->redirectToRoute('_licensing_payment_view', ['id' => $payment->getId()?->toBase58()]);
            }
        }

        $receipts = $this->entityManager->getRepository(Receipt::class)->findBy(['payment' => $payment]);
        $invoice = $payment->getInvoice();

        return $this->render('@SolidInvoiceLicensing/payment_view.html.twig', [
            'payment' => $payment,
            'verification' => $verification,
            'documents' => [] === $receipts ? [] : $this->entityManager->getRepository(IssuedDocument::class)->findBy(['receipt' => $receipts], ['issuedAt' => 'ASC']),
            'applications' => $invoice instanceof Invoice ? $this->entityManager->getRepository(LicenceApplication::class)->findBy(['invoice' => $invoice], ['number' => 'ASC']) : [],
            'form' => $form,
            'correction' => $this->corrections->of($payment, $verification),
            'proof' => $this->proofs->of($payment),
        ]);
    }
}
