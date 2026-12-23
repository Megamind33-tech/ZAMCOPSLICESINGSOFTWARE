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

namespace SolidInvoice\LicensingBundle\Report;

use Brick\Math\BigInteger;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Mpdf\MpdfException;
use Psr\Clock\ClockInterface;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\FinanceBundle\Entity\PaymentVerification;
use SolidInvoice\FinanceBundle\Entity\Receipt;
use SolidInvoice\FinanceBundle\Entity\Reversal;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Model\Statement;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Twig\Environment;
use Twig\Error\Error;
use function array_unique;
use function implode;
use function sprintf;
use function usort;

/**
 * What a client was invoiced and paid, line by line, and what that leaves.
 *
 * Money counts as in {@see IncomeReport}: on the day it was confirmed, and without payments from the client's
 * credit, which counted when that money came in. What is not confirmed yet is only mentioned.
 *
 * @phpstan-type Line array{date: string, kind: 'invoice'|'payment'|'reversal', number: string, note: string, charged: BigInteger, paid: BigInteger, balance: BigInteger}
 * @phpstan-type Account array{opening: BigInteger, lines: list<Line>, charged: BigInteger, paid: BigInteger, closing: BigInteger, unconfirmed: BigInteger}
 * @phpstan-type Entry array{currency: string, date: string, kind: 'invoice'|'payment'|'reversal', number: string, note: string, charged: BigInteger, paid: BigInteger}
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\ClientStatementTest
 */
final readonly class ClientAccount
{
    private const array ORDER = ['invoice' => 0, 'payment' => 1, 'reversal' => 2];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private IncomeReportFile $file,
        private Environment $twig,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array<string, Account> by currency, that of the client first
     */
    public function accounts(Statement $statement): array
    {
        return $this->withArchived(fn (): array => $this->work($statement));
    }

    /**
     * Whether the statement up to today says the same as the invoices and the credit of the client do. It does
     * not when, for example, somebody added credit by hand: no payment is behind that.
     */
    public function agrees(Client $client): bool
    {
        return $this->withArchived(function () use ($client): bool {
            $account = $this->work(Statement::of($client, DateTimeImmutable::createFromInterface($this->clock->now())))[$client->getCurrency()->getCode()];
            $owed = BigInteger::of((string) ($this->entityManager->createQueryBuilder()
                ->select('SUM(i.balance)')
                ->from(Invoice::class, 'i')
                ->where('i.client = :client')
                ->andWhere('i.status IN (:open)')
                ->setParameter('client', $client->getId(), UlidType::NAME)
                ->setParameter('open', [InvoiceStatus::Pending->value, InvoiceStatus::Overdue->value])
                ->getQuery()
                ->getSingleScalarResult() ?? 0));
            // An invoice counts a payment as soon as it is recorded.
            $recorded = BigInteger::zero();

            foreach ($this->unconfirmed($client, true) as $row) {
                $recorded = $recorded->plus(BigInteger::of((string) $row['amount']));
            }

            return $account['closing']->minus($recorded)->isEqualTo($owed->minus($client->getCredit()->getValue()->toBigInteger()));
        });
    }

    /**
     * @throws Error
     * @throws MpdfException
     */
    public function pdf(Statement $statement): string
    {
        return $this->file->pdf($this->twig->render('@SolidInvoiceLicensing/statement_pdf.html.twig', ['statement' => $statement, 'accounts' => $this->accounts($statement)]));
    }

    public function fileName(Statement $statement): string
    {
        return sprintf('zamcops-statement-%s-%s.pdf', ...array_values($statement->period()));
    }

    /**
     * @return array<string, Account>
     */
    private function work(Statement $statement): array
    {
        $client = $statement->getClient();
        $entries = [...$this->invoices($client), ...$this->payments($client), ...$this->reversals($client)];
        usort($entries, static fn (array $a, array $b): int => [$a['date'], self::ORDER[$a['kind']], $a['number']] <=> [$b['date'], self::ORDER[$b['kind']], $b['number']]);

        ['from' => $from, 'until' => $until] = $statement->period();
        $accounts = [$client->getCurrency()->getCode() => $this->emptyAccount()];

        foreach ($entries as $entry) {
            if ($entry['date'] > $until) {
                continue;
            }

            $account = $accounts[$entry['currency']] ?? $this->emptyAccount();
            $account['closing'] = $account['closing']->plus($entry['charged'])->minus($entry['paid']);

            if ($entry['date'] < $from) {
                $account['opening'] = $account['closing'];
            } else {
                $account['charged'] = $account['charged']->plus($entry['charged']);
                $account['paid'] = $account['paid']->plus($entry['paid']);
                $account['lines'][] = ['date' => $entry['date'], 'kind' => $entry['kind'], 'number' => $entry['number'], 'note' => $entry['note'], 'charged' => $entry['charged'], 'paid' => $entry['paid'], 'balance' => $account['closing']];
            }

            $accounts[$entry['currency']] = $account;
        }

        foreach ($this->unconfirmed($client) as $row) {
            $currency = $row['currency'] ?? $client->getCurrency()->getCode();
            $account = $accounts[$currency] ?? $this->emptyAccount();
            $account['unconfirmed'] = $account['unconfirmed']->plus(BigInteger::of((string) $row['amount']));
            $accounts[$currency] = $account;
        }

        return $accounts;
    }

    /**
     * Invoices that were sent, by the date on them. Drafts and cancelled invoices do not count.
     *
     * @return list<Entry>
     */
    private function invoices(Client $client): array
    {
        $rows = $this->entityManager->createQueryBuilder()
            // The applications of a chain share an invoice.
            ->distinct()
            ->select('i.id', 'i.invoiceDate AS date', 'i.invoiceId AS number', 'i.total', 'i.balance', 'i.status', 't.name AS type')
            ->from(Invoice::class, 'i')
            ->leftJoin(LicenceApplication::class, 'a', 'WITH', 'a.invoice = i')
            ->leftJoin('a.licenceType', 't')
            ->where('i.client = :client')
            ->andWhere('i.status NOT IN (:not_sent)')
            ->setParameter('client', $client->getId(), UlidType::NAME)
            ->setParameter('not_sent', [InvoiceStatus::New->value, InvoiceStatus::Draft->value, InvoiceStatus::Cancelled->value])
            ->getQuery()
            ->getArrayResult();
        $entries = [];

        foreach ($rows as $row) {
            // Drafts, cancelled and paid invoices can all be archived. Only the paid ones were ever owed.
            if (InvoiceStatus::Archived === $row['status'] && BigInteger::of((string) $row['balance'])->isPositive()) {
                continue;
            }

            $entries[] = ['currency' => $client->getCurrency()->getCode(), 'date' => $row['date']->format('Y-m-d'), 'kind' => 'invoice', 'number' => (string) $row['number'], 'note' => (string) $row['type'], 'charged' => BigInteger::of((string) $row['total']), 'paid' => BigInteger::zero()];
        }

        return $entries;
    }

    /**
     * @return list<Entry>
     */
    private function payments(Client $client): array
    {
        $receipts = [];

        foreach ($this->entityManager->createQueryBuilder()->select('p.id', 'r.number')->from(Receipt::class, 'r')->join('r.payment', 'p')->where('p.client = :client')->orderBy('r.number')->setParameter('client', $client->getId(), UlidType::NAME)->getQuery()->getArrayResult() as $row) {
            $receipts[(string) $row['id']][] = (string) $row['number'];
        }

        $entries = [];

        foreach ($this->entityManager->createQueryBuilder()
            ->select('p.id', 'v.verifiedAt AS date', 'p.totalAmount AS amount', 'p.currencyCode AS currency', 'm.name AS method')
            ->from(PaymentVerification::class, 'v')
            ->join('v.payment', 'p')
            ->leftJoin('p.method', 'm')
            ->where('p.client = :client')
            ->andWhere('m.id IS NULL OR m.gatewayName <> :credit')
            ->setParameter('client', $client->getId(), UlidType::NAME)
            ->setParameter('credit', 'credit')
            ->getQuery()
            ->getArrayResult() as $row) {
            $entries[] = ['currency' => $row['currency'] ?? $client->getCurrency()->getCode(), 'date' => $this->day($row['date']), 'kind' => 'payment', 'number' => implode(', ', array_unique($receipts[(string) $row['id']] ?? [])), 'note' => (string) $row['method'], 'charged' => BigInteger::zero(), 'paid' => BigInteger::of((string) $row['amount'])];
        }

        return $entries;
    }

    /**
     * The reason stays out: it was written for the office, not for the client.
     *
     * @return list<Entry>
     */
    private function reversals(Client $client): array
    {
        $entries = [];

        foreach ($this->entityManager->createQueryBuilder()
            ->select('r.reversedAt AS date', 'r.number', 'r.amount', 'r.currency')
            ->from(Reversal::class, 'r')
            ->join('r.payment', 'p')
            ->leftJoin('p.method', 'm')
            ->where('p.client = :client')
            ->andWhere('m.id IS NULL OR m.gatewayName <> :credit')
            ->setParameter('client', $client->getId(), UlidType::NAME)
            ->setParameter('credit', 'credit')
            ->getQuery()
            ->getArrayResult() as $row) {
            $entries[] = ['currency' => (string) $row['currency'], 'date' => $this->day($row['date']), 'kind' => 'reversal', 'number' => (string) $row['number'], 'note' => '', 'charged' => BigInteger::zero(), 'paid' => BigInteger::of((string) $row['amount'])->negated()];
        }

        return $entries;
    }

    /**
     * @return list<array{amount: int|string, currency: ?string}>
     */
    private function unconfirmed(Client $client, bool $onInvoice = false): array
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('p.totalAmount AS amount', 'p.currencyCode AS currency')
            ->from(Payment::class, 'p')
            ->leftJoin('p.method', 'm')
            ->where('p.client = :client')
            ->andWhere('p.status = :captured')
            ->andWhere('m.id IS NULL OR m.gatewayName <> :credit')
            ->andWhere(sprintf('NOT EXISTS (SELECT v.id FROM %s v WHERE v.payment = p)', PaymentVerification::class))
            ->setParameter('client', $client->getId(), UlidType::NAME)
            ->setParameter('captured', PaymentStatus::Captured->value)
            ->setParameter('credit', 'credit');

        if ($onInvoice) {
            $query->andWhere('p.invoice IS NOT NULL');
        }

        return $query->getQuery()->getArrayResult();
    }

    /**
     * @return Account
     */
    private function emptyAccount(): array
    {
        return ['opening' => BigInteger::zero(), 'lines' => [], 'charged' => BigInteger::zero(), 'paid' => BigInteger::zero(), 'closing' => BigInteger::zero(), 'unconfirmed' => BigInteger::zero()];
    }

    private function day(DateTimeInterface $moment): string
    {
        return DateTimeImmutable::createFromInterface($moment)->setTimezone(new DateTimeZone(IncomeReport::TIME_ZONE))->format('Y-m-d');
    }

    /**
     * An invoice that was archived since still counts.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    private function withArchived(callable $callback): mixed
    {
        $filters = $this->entityManager->getFilters();

        if (! $filters->isEnabled('archivable')) {
            return $callback();
        }

        $filters->suspend('archivable');

        try {
            return $callback();
        } finally {
            $filters->restore('archivable');
        }
    }
}
