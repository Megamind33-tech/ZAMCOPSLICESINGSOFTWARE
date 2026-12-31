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
use SolidInvoice\FinanceBundle\Entity\PaymentVerification;
use SolidInvoice\FinanceBundle\Enum\VerificationMethod;
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\FinanceBundle\Service\FinanceTransaction;
use SolidInvoice\FinanceBundle\Service\PaymentVerifier;
use SolidInvoice\FinanceBundle\Service\ReceiptIssuer;
use SolidInvoice\PaymentBundle\Entity\Payment;
use function trim;

/**
 * Money recorded by hand comes with its proof, so saving it also confirms it: the receipt and any licence follow at once.
 */
final readonly class HandPayments
{
    public function __construct(
        private PaymentVerifier $verifier,
        private ReceiptIssuer $receipts,
        private CurrentActor $actor,
        private FinanceTransaction $transaction,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function confirm(Payment $payment, ?Actor $by = null): void
    {
        $by ??= $this->actor->get();
        $reference = trim((string) $payment->getReference());

        // Together or not at all: a confirmed payment always has its receipt.
        $this->transaction->run(function () use ($payment, $reference, $by): void {
            // Never a second receipt for money that was confirmed in the meantime.
            if (null !== $this->entityManager->getRepository(PaymentVerification::class)->findOneBy(['payment' => $payment])) {
                return;
            }

            $this->verifier->verify($payment, VerificationMethod::ManualEvidence, '' === $reference ? 'Proof of payment attached' : $reference, $by);
            $this->receipts->issue($payment, $by);
        });
    }
}
