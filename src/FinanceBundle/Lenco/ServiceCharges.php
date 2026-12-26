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
use Brick\Math\RoundingMode;
use Doctrine\ORM\EntityManagerInterface;
use Money\Currency;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SolidInvoice\FinanceBundle\Entity\Reversal;
use SolidInvoice\FinanceBundle\Entity\ServiceCharge;
use SolidInvoice\FinanceBundle\Enum\ServiceChargeStatus;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\MoneyBundle\Currency\CurrencyScale;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Entity\PaymentMethod;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Attribute\AsTwigFunction;
use function array_filter;
use function array_map;
use function array_values;
use function count;
use function explode;
use function implode;
use function preg_match;
use function sprintf;

/**
 * The service charge: a share of every online payment, sent out of the office's Lenco account to the
 * account named in the server's settings. It is deliberately not a setting inside the application,
 * so that nobody signed in to it can send the money elsewhere. Nothing is charged while that
 * setting is empty, and nothing that was paid before it was filled in.
 *
 * @see \SolidInvoice\FinanceBundle\Tests\Functional\ServiceChargeTest
 */
final readonly class ServiceCharges
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private LencoClient $lenco,
        private CurrencyScale $scale,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        #[Autowire(env: 'SOLIDINVOICE_SERVICE_CHARGE_TO')]
        private string $to,
        #[Autowire(env: 'SOLIDINVOICE_SERVICE_CHARGE_PERCENT')]
        private string $percent,
        #[Autowire(env: 'SOLIDINVOICE_SERVICE_CHARGE_FROM')]
        private string $from,
    ) {
    }

    /** Notes what is due on money that has just arrived. The caller saves it. */
    public function record(Payment $payment): void
    {
        if ('' === $this->to) {
            return;
        }

        $amount = BigDecimal::of($payment->getTotalAmount())
            ->multipliedBy($this->percent)
            ->dividedBy(100, 0, RoundingMode::HalfEven)
            ->toBigInteger();

        if ($amount->isPositive()) {
            $this->entityManager->persist(new ServiceCharge($payment, $amount, $this->clock->now()));
        }
    }

    /**
     * @return list<ServiceCharge>
     */
    #[AsTwigFunction('service_charges')]
    public function ofInvoice(Invoice $invoice): array
    {
        /** @var list<ServiceCharge> $charges */
        $charges = $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(ServiceCharge::class, 'c')
            ->join('c.payment', 'p')
            ->where('p.invoice = :invoice')
            ->setParameter('invoice', $invoice->getId(), UlidType::NAME)
            ->orderBy('c.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $charges;
    }

    /** Sends what is still due in the current office, and asks after what is on its way. */
    public function sendDue(): int
    {
        if ('' === $this->to) {
            return 0;
        }

        $charges = $this->entityManager->getRepository(ServiceCharge::class)->findBy(['status' => [ServiceChargeStatus::Due, ServiceChargeStatus::Sending]], ['id' => 'ASC']);

        foreach ($charges as $charge) {
            try {
                $this->send($charge);
            } catch (LencoException $e) {
                // It is not known whether it was sent. The next round asks Lenco first.
                $charge->note($e->getMessage());
                $this->logger->warning('No clear answer from Lenco about a service charge.', ['reference' => $charge->getReference(), 'exception' => $e]);
            }

            $this->entityManager->flush();
        }

        return count($charges);
    }

    /**
     * @throws LencoException
     */
    private function send(ServiceCharge $charge): void
    {
        $payment = $charge->getPayment();
        $method = $payment->getMethod();

        if (! $method instanceof PaymentMethod || (bool) ($method->getConfig()['sandbox'] ?? false)) {
            return;
        }

        // Lenco is asked first, so that money is never sent twice under one reference.
        $transfer = $this->lenco->findTransfer($method, $charge->getReference());

        if (! $transfer instanceof LencoTransfer) {
            // Money that was given back to the client is not charged for.
            if (PaymentStatus::Captured !== $payment->getStatus() || null !== $this->entityManager->getRepository(Reversal::class)->findOneBy(['payment' => $payment])) {
                $charge->notSent('The payment was reversed, so nothing is sent.');

                return;
            }

            [$path, $recipient] = $this->recipient();

            try {
                $transfer = $this->lenco->transfer($method, $path, [
                    'accountId' => $this->account($method),
                    'amount' => (float) (string) BigDecimal::of($charge->getAmount())->dividedBy($this->scale->factorFor(new Currency($charge->getCurrency())), 2, RoundingMode::Unnecessary),
                    'reference' => $charge->getReference(),
                    'narration' => 'Service charge',
                ] + $recipient);
            } catch (LencoRefusal $e) {
                $charge->notSent($e->getMessage());
                $this->logger->error('Lenco refused to send a service charge.', ['reference' => $charge->getReference(), 'reason' => $e->getMessage()]);

                return;
            }
        }

        match ($transfer->status) {
            'successful' => $charge->sent($transfer->lencoReference, $this->clock->now()),
            'failed' => $charge->failed($transfer->failure),
            default => $charge->sending($transfer->lencoReference),
        };
    }

    /**
     * @return array{string, array<string, string>} where to ask Lenco to send it, and to whom
     *
     * @throws LencoException when the setting cannot be read
     */
    private function recipient(): array
    {
        // Another business is paid by its till number; an account id only reaches one's own accounts.
        if (1 === preg_match('/^lenco:[0-9]{4,12}$/', $this->to)) {
            return ['/transfers/lenco-merchant', ['tillNumber' => explode(':', $this->to)[1]]];
        }

        if (1 === preg_match('/^lenco:[0-9a-f-]{36}$/i', $this->to)) {
            return ['/transfers/account', ['creditAccountId' => explode(':', $this->to)[1]]];
        }

        if (1 === preg_match('/^mobile:(airtel|mtn|zamtel):0[0-9]{9}$/', $this->to)) {
            [, $network, $phone] = explode(':', $this->to);

            return ['/transfers/mobile-money', ['phone' => $phone, 'operator' => $network, 'country' => 'zm']];
        }

        if (1 === preg_match('/^bank:[0-9a-z-]+:[0-9]+$/i', $this->to)) {
            [, $bank, $number] = explode(':', $this->to);

            return ['/transfers/bank-account', ['bankId' => $bank, 'accountNumber' => $number, 'country' => 'zm']];
        }

        throw new LencoException('SERVICE_CHARGE_TO is not written as lenco:, mobile: or bank:. See deploy/.env.example.');
    }

    /**
     * The account the money is taken from.
     *
     * @throws LencoException
     */
    private function account(PaymentMethod $method): string
    {
        if ('' !== $this->from) {
            return $this->from;
        }

        $accounts = $this->lenco->accounts($method);
        $kwacha = array_values(array_filter($accounts, static fn (array $account): bool => MobileMoney::CURRENCY === ($account['currency'] ?? null)));

        if (1 !== count($kwacha) || '' === (string) ($kwacha[0]['id'] ?? '')) {
            // Listed so that whoever reads this can copy the right id into the setting.
            $shown = array_map(static fn (array $account): string => sprintf('%s %s %s', $account['currency'] ?? '?', $account['id'] ?? '?', $account['details']['accountName'] ?? ''), $accounts);

            throw new LencoException(sprintf('Set SERVICE_CHARGE_FROM to the id of the account to pay from. Lenco shows: %s', [] === $shown ? 'no accounts' : implode('; ', $shown)));
        }

        return (string) $kwacha[0]['id'];
    }
}
