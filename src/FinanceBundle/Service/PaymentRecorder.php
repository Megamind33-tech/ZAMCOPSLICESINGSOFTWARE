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
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Entity\Contact;
use SolidInvoice\FinanceBundle\Exception\FinanceException;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Entity\PaymentMethod;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use function sprintf;
use function trim;

/**
 * Records money that arrived without an invoice to put it on, such as one deposit for several
 * invoices. It is confirmed like any other payment, and then used for invoices.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\PaymentCorrectionTest
 */
final readonly class PaymentRecorder
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private FinanceTransaction $transaction,
        private AuditTrail $audit,
    ) {
    }

    public function record(Client $client, BigInteger $amount, string $currency, PaymentMethod $method, string $reference, DateTimeInterface $paidAt, Actor $by): Payment
    {
        return $this->transaction->run(function () use ($client, $amount, $currency, $method, $reference, $paidAt, $by): Payment {
            $reference = trim($reference);

            if (! $amount->isPositive()) {
                throw FinanceException::because('A payment must be for a positive amount.');
            }

            if ($client->getCurrency()->getCode() !== $currency) {
                throw FinanceException::because(sprintf('This client is billed in %s, not in %s.', $client->getCurrency()->getCode(), $currency));
            }

            // Also catches a form that was sent twice.
            if ('' === $reference || $this->entityManager->getRepository(Payment::class)->findOneBy(['client' => $client, 'reference' => $reference, 'status' => PaymentStatus::Captured]) instanceof Payment) {
                throw FinanceException::because(sprintf('A payment of this client with the reference "%s" is already recorded.', $reference));
            }

            $contact = $client->getContacts()->first();

            $payment = new Payment();
            $payment->setStatus(PaymentStatus::Captured);
            $payment->setMethod($method);
            $payment->setTotalAmount($amount->toInt());
            $payment->setCurrencyCode($currency);
            $payment->setDescription('');
            $payment->setClient($client);
            $payment->setNumber($reference);
            $payment->setClientEmail($contact instanceof Contact ? $contact->getEmail() : null);
            $payment->setReference($reference);
            $payment->setCompleted($paidAt);
            $payment->setCompany($client->getCompany());

            $this->entityManager->persist($payment);
            $this->entityManager->flush();

            $this->audit->record('payment.recorded', 'payment', (string) $payment->getId(), $by, [
                'amount' => (string) $amount,
                'currency' => $currency,
                'reference' => $reference,
            ]);

            return $payment;
        });
    }
}
