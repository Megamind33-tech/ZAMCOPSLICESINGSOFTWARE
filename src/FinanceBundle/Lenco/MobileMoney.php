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

namespace SolidInvoice\FinanceBundle\Lenco;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\Exception\MathException;
use DateTimeImmutable;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Money\Currency;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SolidInvoice\FinanceBundle\Entity\PaymentVerification;
use SolidInvoice\FinanceBundle\Enum\VerificationMethod;
use SolidInvoice\FinanceBundle\Exception\FinanceException;
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\FinanceBundle\Service\AllocationLedger;
use SolidInvoice\FinanceBundle\Service\FinanceTransaction;
use SolidInvoice\FinanceBundle\Service\InvoiceSettlement;
use SolidInvoice\FinanceBundle\Service\PaymentVerifier;
use SolidInvoice\FinanceBundle\Service\ReceiptIssuer;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Model\Graph;
use SolidInvoice\MoneyBundle\Currency\CurrencyScale;
use SolidInvoice\NotificationBundle\Notification\NotificationManager;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Entity\PaymentMethod;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidInvoice\PaymentBundle\Notification\PaymentReceivedNotification;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Workflow\WorkflowInterface;
use Throwable;
use Twig\Attribute\AsTwigFunction;
use function count;
use function hash;
use function hash_equals;
use function hash_hmac;
use function in_array;
use function sprintf;
use function trim;

/**
 * Mobile money and cards through Lenco. A payment counts only after this system has itself asked Lenco about
 * it and been told that it succeeded, for the right amount: neither the client's browser nor the
 * content of an incoming notification is taken as proof.
 *
 * @see \SolidInvoice\FinanceBundle\Tests\Functional\MobileMoneyTest
 */
final readonly class MobileMoney
{
    public const string FACTORY = 'lenco';

    /** Lenco collects in kwacha in Zambia. */
    public const string CURRENCY = 'ZMW';

    /** While the client may still be looking at the phone, they are not asked for the same money again. */
    private const string APPROVAL_TIME = '-5 minutes';

    /** The pay page is public, so nobody may use it to pester phones. */
    private const int ATTEMPTS_PER_HOUR = 10;

    /** Money may still turn out to have arrived for a payment in one of these states. */
    private const array OPEN = [PaymentStatus::New, PaymentStatus::Pending, PaymentStatus::Failed, PaymentStatus::Expired, PaymentStatus::Unknown];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private FinanceTransaction $transaction,
        private LencoClient $lenco,
        private AllocationLedger $ledger,
        private InvoiceSettlement $settlement,
        private PaymentVerifier $verifier,
        private ReceiptIssuer $receipts,
        private WorkflowInterface $invoiceStateMachine,
        private NotificationManager $notifications,
        private CurrencyScale $scale,
        private ServiceCharges $serviceCharges,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /** The connected Lenco account of the current office, if mobile money is switched on. */
    public function method(): ?PaymentMethod
    {
        return $this->entityManager->getRepository(PaymentMethod::class)->findOneBy(['factoryName' => self::FACTORY, 'enabled' => true]);
    }

    #[AsTwigFunction('mobile_money_ready')]
    public function isOffered(): bool
    {
        return $this->method() instanceof PaymentMethod;
    }

    /**
     * The public key that opens Lenco's card window. Cards are offered only once it is entered.
     */
    public function cardKey(): ?string
    {
        $key = trim((string) ($this->method()?->getConfig()['public_key'] ?? ''));

        return '' === $key ? null : $key;
    }

    /** Also works before an office is selected: the method itself is not loaded, because its key is encrypted. */
    public function find(string $reference): ?Payment
    {
        /** @var list<Payment> $payments */
        $payments = $this->entityManager->createQueryBuilder()
            ->select('p')
            ->from(Payment::class, 'p')
            ->join('p.method', 'm')
            ->where('p.reference = :reference')
            ->andWhere('m.factoryName = :factory')
            ->setParameter('reference', $reference)
            ->setParameter('factory', self::FACTORY)
            ->getQuery()
            ->getResult();

        return $payments[0] ?? null;
    }

    /**
     * Asks the client's phone for the money. When a request is still waiting on a phone, that one is
     * returned instead of asking twice.
     *
     * @param BigInteger $amount in minor units
     *
     * @throws FinanceException when the payment is not allowed
     */
    public function request(Invoice $invoice, BigInteger $amount, string $phone, string $network): Payment
    {
        [$payment, $isNew] = $this->open($invoice, $amount, ['phone' => $phone, 'network' => $network], 'Mobile money');
        $method = $payment->getMethod();
        \assert($method instanceof PaymentMethod);

        if (! $isNew) {
            return $payment;
        }

        try {
            $collection = $this->lenco->requestMobileMoney($method, (string) $payment->getReference(), $this->inKwacha($amount), $phone, $network);
        } catch (LencoRefusal $e) {
            $this->fail($payment, $e->getMessage());

            return $payment;
        } catch (LencoException $e) {
            // The phone may well have been asked. The status page and the regular check find out.
            $this->logger->warning('No clear answer from Lenco to a mobile money request.', ['payment' => $payment->getReference(), 'exception' => $e]);

            return $payment;
        }

        if ($collection->isFailed()) {
            $this->fail($payment, $collection->failure);
        }

        return $payment;
    }

    /**
     * Writes down a card payment that the client is about to make in Lenco's window. Nothing is
     * asked of anybody yet, and nothing counts until Lenco says the money arrived.
     *
     * @param BigInteger $amount in minor units
     *
     * @throws FinanceException when the payment is not allowed
     */
    public function openCardPayment(Invoice $invoice, BigInteger $amount, string $email): Payment
    {
        if (null === $this->cardKey()) {
            throw FinanceException::because('Card payments are not switched on.');
        }

        return $this->open($invoice, $amount, ['channel' => 'card', 'email' => $email], 'Card payments')[0];
    }

    /**
     * Asks Lenco how the payment stands and records what it says. Safe to repeat any number of times.
     *
     * @throws LencoException when Lenco gives no answer
     */
    public function refresh(Payment $payment): void
    {
        $method = $payment->getMethod();

        if (! $method instanceof PaymentMethod || self::FACTORY !== $method->getFactoryName()) {
            return;
        }

        if (in_array($payment->getStatus(), self::OPEN, true)) {
            $isTest = (bool) ($payment->getDetails()['sandbox'] ?? false);

            // The test and the live system do not know each other's payments.
            if ($isTest !== (bool) ($method->getConfig()['sandbox'] ?? false)) {
                return;
            }

            $collection = $this->lenco->find($method, (string) $payment->getReference());

            if (! $collection instanceof LencoCollection) {
                if (PaymentStatus::Pending === $payment->getStatus() && $payment->getCreated() < $this->now()->modify('-15 minutes')) {
                    $this->fail($payment, null);
                }

                return;
            }

            if ($collection->isFailed()) {
                $this->fail($payment, $collection->failure);

                return;
            }

            if (! $collection->isSuccessful() || ! $this->capture($payment, $collection, $isTest)) {
                return;
            }

            $this->tellStaff($payment);
        }

        $this->receipt($payment);
    }

    /** Whether the notification was signed with the key of the connected Lenco account. */
    public function isSignedByLenco(string $body, string $signature): bool
    {
        foreach ($this->entityManager->getRepository(PaymentMethod::class)->findBy(['factoryName' => self::FACTORY]) as $method) {
            $token = (string) ($method->getConfig()['api_token'] ?? '');

            if ('' !== $token && hash_equals(hash_hmac('sha512', $body, hash('sha256', $token)), $signature)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Payments that Lenco may have news about, or that arrived but still lack their receipt.
     *
     * @return list<Payment>
     */
    public function unfinished(): array
    {
        /** @var list<Payment> $payments */
        $payments = $this->entityManager->createQueryBuilder()
            ->select('p')
            ->from(Payment::class, 'p')
            ->join('p.method', 'm')
            ->where('m.factoryName = :factory')
            ->andWhere(sprintf('(p.status = :pending AND p.created > :since) OR (p.status = :captured AND NOT EXISTS (SELECT v.id FROM %s v WHERE v.payment = p))', PaymentVerification::class))
            ->setParameter('factory', self::FACTORY)
            ->setParameter('pending', PaymentStatus::Pending->value)
            ->setParameter('captured', PaymentStatus::Captured->value)
            ->setParameter('since', $this->now()->modify('-7 days'))
            ->orderBy('p.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $payments;
    }

    /**
     * Records money that Lenco says has arrived.
     *
     * @return bool whether it was recorded just now
     */
    private function capture(Payment $payment, LencoCollection $collection, bool $isTest): bool
    {
        return $this->transaction->run(function () use ($payment, $collection, $isTest): bool {
            $this->entityManager->refresh($payment, LockMode::PESSIMISTIC_WRITE);

            // The notification, the status page and the regular check can all get here at the same time.
            if (! in_array($payment->getStatus(), self::OPEN, true)) {
                return false;
            }

            if ($collection->reference !== $payment->getReference() || $collection->currency !== $payment->getCurrencyCode() || '' === $collection->lencoReference || ! $this->isAmountOf($payment, $collection->amount)) {
                $payment->setMessage(sprintf('Lenco reports %s %s for this payment (Lenco reference %s), which is not what was asked for. Check it with Lenco.', $collection->currency, $collection->amount, $collection->lencoReference));
                $this->entityManager->flush();
                $this->logger->critical('Lenco reports a payment that differs from the request.', ['payment' => $payment->getReference(), 'lenco' => $collection->lencoReference]);

                return false;
            }

            $payment->setDetails([...$payment->getDetails(), 'lenco_reference' => $collection->lencoReference]);

            if ($isTest) {
                $payment->setStatus(PaymentStatus::Cancelled);
                $payment->setMessage('Test payment: it succeeded in the Lenco test system. No money moved, so the invoice stays unpaid.');
                $this->entityManager->flush();

                return false;
            }

            $invoice = $payment->getInvoice();

            if ($invoice instanceof Invoice) {
                $this->entityManager->refresh($invoice, LockMode::PESSIMISTIC_WRITE);

                // Paid some other way in the meantime. The money is the client's, so it becomes their credit.
                if (! $this->invoiceStateMachine->can($invoice, Graph::TRANSITION_PAY) || $this->ledger->paymentAmount($payment)->isGreaterThan($this->ledger->outstandingOnInvoice($invoice))) {
                    $payment->setNotes(sprintf('Arrived for invoice %s, which no longer needed it. Kept as credit of the client.', $invoice->getInvoiceId()));
                    $payment->detachFromInvoice();
                    $invoice = null;
                }
            }

            $payment->setStatus(PaymentStatus::Captured);
            $payment->setCompleted($this->now());
            $payment->setMessage('');
            // In the same step as the money is recorded, so that neither is ever without the other.
            $this->serviceCharges->record($payment);
            $this->entityManager->flush();

            if ($invoice instanceof Invoice) {
                $this->settlement->refresh($invoice);
            }

            return true;
        });
    }

    /**
     * Confirms the payment on Lenco's word and issues its receipt. Money that has arrived stays recorded
     * even when this fails; the regular check tries again and Finance can do it by hand.
     */
    private function receipt(Payment $payment): void
    {
        $evidence = (string) ($payment->getDetails()['lenco_reference'] ?? '');

        if (PaymentStatus::Captured !== $payment->getStatus() || '' === $evidence) {
            return;
        }

        try {
            $this->transaction->run(function () use ($payment, $evidence): void {
                $this->entityManager->refresh($payment, LockMode::PESSIMISTIC_WRITE);

                // A receipt follows its confirmation in the same step, so this was done before.
                if ($this->entityManager->getRepository(PaymentVerification::class)->findOneBy(['payment' => $payment]) instanceof PaymentVerification) {
                    return;
                }

                $by = new Actor('system', 'ZAMCOPS online payments');
                $this->verifier->verify($payment, VerificationMethod::GatewayConfirmed, 'Lenco ' . $evidence, $by);
                $this->receipts->issue($payment, $by);
            });
        } catch (Throwable $e) {
            $this->logger->critical('A mobile money payment arrived, but its receipt could not be issued.', ['payment' => $payment->getReference(), 'exception' => $e]);
        }
    }

    /**
     * Saved before Lenco hears of it: whatever happens next, there is a record to ask about.
     *
     * @param BigInteger            $amount  in minor units
     * @param array<string, string> $details
     *
     * @return array{Payment, bool} the payment, and whether it is a new one
     *
     * @throws FinanceException
     */
    private function open(Invoice $invoice, BigInteger $amount, array $details, string $what): array
    {
        $method = $this->method() ?? throw FinanceException::because($what . ' is not switched on.');
        $isCard = 'card' === ($details['channel'] ?? null);

        return $this->transaction->run(function () use ($invoice, $amount, $details, $what, $method, $isCard): array {
            $this->entityManager->refresh($invoice, LockMode::PESSIMISTIC_WRITE);

            if (! $this->invoiceStateMachine->can($invoice, Graph::TRANSITION_PAY)) {
                throw FinanceException::because('This invoice cannot be paid any more.');
            }

            if (self::CURRENCY !== $invoice->getCurrency()->getCode()) {
                throw FinanceException::because($what . ' can only be used for invoices in kwacha.');
            }

            if (! $amount->isPositive() || $amount->isGreaterThan($this->ledger->outstandingOnInvoice($invoice))) {
                throw FinanceException::because('Enter an amount up to what is still to be paid.');
            }

            $recent = $this->recentAttempts($invoice);

            // Only a request to a phone is waited for; a card window may simply have been closed.
            foreach ($isCard ? [] : $recent as $attempt) {
                if ('card' !== ($attempt->getDetails()['channel'] ?? null) && PaymentStatus::Pending === $attempt->getStatus() && $attempt->getCreated() > $this->now()->modify(self::APPROVAL_TIME)) {
                    return [$attempt, false];
                }
            }

            if (count($recent) >= self::ATTEMPTS_PER_HOUR) {
                throw FinanceException::because('This has been tried too many times. Please try again in an hour.');
            }

            $payment = new Payment();
            $payment->setInvoice($invoice);
            $payment->setClient($invoice->getClient());
            $payment->setMethod($method);
            $payment->setStatus(PaymentStatus::Pending);
            $payment->setTotalAmount($amount->toInt());
            $payment->setCurrencyCode(self::CURRENCY);
            $payment->setDescription('');
            $payment->setNumber((string) $invoice->getId());
            $payment->setReference('ZAMCOPS-' . new Ulid()->toString());
            $payment->setDetails([...$details, 'sandbox' => (bool) ($method->getConfig()['sandbox'] ?? false) ? '1' : '']);
            $invoice->addPayment($payment);
            $this->entityManager->persist($payment);
            $this->entityManager->flush();

            return [$payment, true];
        });
    }

    /** The amount as Lenco writes it: in kwacha, not ngwee. */
    public function amountOf(Payment $payment): string
    {
        return $this->inKwacha($this->ledger->paymentAmount($payment));
    }

    private function fail(Payment $payment, ?string $reason): void
    {
        $this->transaction->run(function () use ($payment, $reason): void {
            $this->entityManager->refresh($payment, LockMode::PESSIMISTIC_WRITE);

            if (PaymentStatus::Pending !== $payment->getStatus()) {
                return;
            }

            $payment->setStatus(PaymentStatus::Failed);
            $payment->setMessage($reason ?? '');
            $this->entityManager->flush();
        });
    }

    private function tellStaff(Payment $payment): void
    {
        try {
            $this->notifications->sendNotification(new PaymentReceivedNotification(['payment' => $payment]));
        } catch (Throwable $e) {
            $this->logger->error('The staff could not be told about a mobile money payment.', ['payment' => $payment->getReference(), 'exception' => $e]);
        }
    }

    /**
     * @return list<Payment>
     */
    private function recentAttempts(Invoice $invoice): array
    {
        /** @var list<Payment> $attempts */
        $attempts = $this->entityManager->createQueryBuilder()
            ->select('p')
            ->from(Payment::class, 'p')
            ->join('p.method', 'm')
            ->where('p.invoice = :invoice')
            ->andWhere('m.factoryName = :factory')
            ->andWhere('p.created > :since')
            ->setParameter('invoice', $invoice->getId(), UlidType::NAME)
            ->setParameter('factory', self::FACTORY)
            ->setParameter('since', $this->now()->modify('-1 hour'))
            ->getQuery()
            ->getResult();

        return $attempts;
    }

    private function inKwacha(BigInteger $amount): string
    {
        return (string) BigDecimal::ofUnscaledValue($amount, $this->scale->subunitFor(new Currency(self::CURRENCY)));
    }

    private function isAmountOf(Payment $payment, string $amount): bool
    {
        try {
            return BigDecimal::of($amount)->isEqualTo($this->inKwacha($this->ledger->paymentAmount($payment)));
        } catch (MathException) {
            return false;
        }
    }

    private function now(): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($this->clock->now());
    }
}
