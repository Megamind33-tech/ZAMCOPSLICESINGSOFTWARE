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

use DateTimeImmutable;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Repository\CreditRepository;
use SolidInvoice\FinanceBundle\Entity\PaymentVerification;
use SolidInvoice\FinanceBundle\Enum\VerificationMethod;
use SolidInvoice\FinanceBundle\Exception\FinanceException;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use function sprintf;
use function trim;

/**
 * Confirms that money really arrived. Nothing downstream (allocation, receipt) works on a
 * payment that has not been through here.
 */
final readonly class PaymentVerifier
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private FinanceTransaction $transaction,
        private CreditRepository $creditRepository,
        private AllocationLedger $ledger,
        private AuditTrail $audit,
        private ClockInterface $clock,
    ) {
    }

    public function verify(Payment $payment, VerificationMethod $method, string $evidenceReference, Actor $verifier): PaymentVerification
    {
        return $this->transaction->run(function () use ($payment, $method, $evidenceReference, $verifier): PaymentVerification {
            $this->entityManager->refresh($payment, LockMode::PESSIMISTIC_WRITE);

            $existing = $this->entityManager->getRepository(PaymentVerification::class)->findOneBy(['payment' => $payment]);

            if ($existing instanceof PaymentVerification) {
                return $existing;
            }

            if ($payment->getStatus() !== PaymentStatus::Captured) {
                throw FinanceException::because(sprintf('Only a captured payment can be verified; this one is "%s".', $payment->getStatus()?->value ?? 'unknown'));
            }

            $evidenceReference = trim($evidenceReference);

            if ($evidenceReference === '') {
                throw FinanceException::because('A verification needs an evidence reference (gateway transaction id, bank statement line or deposit slip).');
            }

            $client = $payment->getClient();

            if (! $client instanceof Client) {
                throw FinanceException::because('A payment without a customer cannot be verified.');
            }

            if (! $this->ledger->paymentAmount($payment)->isPositive()) {
                throw FinanceException::because('A payment must be for a positive amount.');
            }

            $verification = new PaymentVerification($payment, $method, $evidenceReference, $verifier->id, $verifier->label, DateTimeImmutable::createFromInterface($this->clock->now()));
            $this->entityManager->persist($verification);
            $this->entityManager->flush();

            // A payment recorded against an invoice is already applied to it. Any other verified
            // payment is customer money waiting to be allocated, i.e. available credit.
            if ($payment->getInvoice() === null) {
                $this->creditRepository->addCredit($client, $this->ledger->paymentAmount($payment));
            }

            $this->audit->record('payment.verified', 'payment', (string) $payment->getId(), $verifier, [
                'method' => $method->value,
                'evidence' => $evidenceReference,
                'amount' => (string) $this->ledger->paymentAmount($payment),
                'currency' => (string) $payment->getCurrencyCode(),
            ]);

            return $verification;
        });
    }
}
