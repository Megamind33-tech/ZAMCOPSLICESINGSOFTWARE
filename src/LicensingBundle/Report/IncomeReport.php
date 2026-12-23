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
use Brick\Math\BigNumber;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use SolidInvoice\FinanceBundle\Entity\PaymentAllocation;
use SolidInvoice\FinanceBundle\Entity\PaymentVerification;
use SolidInvoice\FinanceBundle\Entity\Receipt;
use SolidInvoice\FinanceBundle\Entity\Reversal;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidInvoice\SettingsBundle\SystemConfig;
use Symfony\Component\Uid\Ulid;
use function array_column;
use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function date_default_timezone_get;
use function implode;
use function is_int;
use function is_string;
use function ksort;
use function range;
use function sprintf;

/**
 * What was invoiced, received and reversed, month by month.
 *
 * Money counts on the day it was confirmed, and a reversal on the day it was approved. Those records
 * cannot be changed afterwards, so neither can the income of a month that is over. A payment from a
 * client's credit is left out: that money counted when it came in.
 *
 * @phpstan-type Row array{date: DateTimeImmutable, number: string, client: string, currency: string, amount: BigInteger, id: string, type: ?string, method: ?string, note: ?string, parts: list<array{type: string, amount: BigInteger}>}
 * @phpstan-type Totals array{invoiced: BigInteger, received: BigInteger, reversed: BigInteger, income: BigInteger}
 * @phpstan-type Month array{month: DateTimeImmutable, invoices: list<Row>, payments: list<Row>, reversals: list<Row>, totals: array<string, Totals>, types: array<string, array<string, Totals>>, methods: array<string, array<string, Totals>>}
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\IncomeReportTest
 */
final readonly class IncomeReport
{
    /** Months begin and end at midnight here, whatever the server's own clock says. */
    public const string TIME_ZONE = 'Africa/Lusaka';

    /** Stand for an invoice without a licence, and for money that is not used for an invoice. */
    public const string OTHER = 'other';

    public const string UNUSED = 'unused';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private SystemConfig $systemConfig,
    ) {
    }

    /**
     * @return array{months: array<int, Month>, totals: array<string, Totals>} the months by number
     */
    public function year(int $year): array
    {
        $from = new DateTimeImmutable(sprintf('%04d-01-01', $year), new DateTimeZone(self::TIME_ZONE));
        $until = $from->modify('+1 year');
        $filters = $this->entityManager->getFilters();
        $suspend = $filters->isEnabled('archivable');

        // An archived client or invoice is still part of what happened.
        if ($suspend) {
            $filters->suspend('archivable');
        }

        try {
            [$invoices, $payments, $reversals] = [$this->invoices($from, $until), $this->payments($from, $until), $this->reversals($from, $until)];
        } finally {
            if ($suspend) {
                $filters->restore('archivable');
            }
        }

        $months = [];

        foreach (range(1, 12) as $number) {
            $in = static fn (array $row): bool => (int) $row['date']->format('n') === $number;
            $months[$number] = $this->month($from->setDate($year, $number, 1), array_values(array_filter($invoices, $in)), array_values(array_filter($payments, $in)), array_values(array_filter($reversals, $in)));
        }

        return ['months' => $months, 'totals' => $this->totals($invoices, $payments, $reversals)];
    }

    /**
     * Payments of this month that nobody confirmed yet, and which therefore count nowhere.
     */
    public function unconfirmed(DateTimeImmutable $month): int
    {
        $from = $month->modify('first day of this month midnight');

        return (int) $this->between($this->entityManager->createQueryBuilder(), 'p.completed', $from, $from->modify('+1 month'))
            ->select('COUNT(p.id)')
            ->from(Payment::class, 'p')
            ->leftJoin('p.method', 'm')
            ->andWhere('p.status = :captured')
            ->andWhere('m.id IS NULL OR m.gatewayName <> :credit')
            ->andWhere(sprintf('NOT EXISTS (SELECT v.id FROM %s v WHERE v.payment = p)', PaymentVerification::class))
            ->setParameter('captured', PaymentStatus::Captured->value)
            ->setParameter('credit', 'credit')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @param list<Row> $invoices
     * @param list<Row> $payments
     * @param list<Row> $reversals
     *
     * @return Month
     */
    private function month(DateTimeImmutable $month, array $invoices, array $payments, array $reversals): array
    {
        $types = $methods = [];

        foreach (['invoiced' => $invoices, 'received' => $payments, 'reversed' => $reversals] as $column => $rows) {
            foreach ($rows as $row) {
                foreach ($row['parts'] as $part) {
                    $this->count($types[$row['currency']], $part['type'], $column, $part['amount']);
                }

                if ('invoiced' !== $column) {
                    $this->count($methods[$row['currency']], $row['method'] ?? self::OTHER, $column, $row['amount']);
                }
            }
        }

        $sort = static function (array $groups): array {
            ksort($groups);

            return $groups;
        };

        return [
            'month' => $month,
            'invoices' => $invoices,
            'payments' => $payments,
            'reversals' => $reversals,
            'totals' => $this->totals($invoices, $payments, $reversals),
            'types' => array_map($sort, $types),
            'methods' => array_map($sort, $methods),
        ];
    }

    /**
     * @param list<Row> $invoices
     * @param list<Row> $payments
     * @param list<Row> $reversals
     *
     * @return array<string, Totals> by currency, and always one for the currency of the office
     */
    private function totals(array $invoices, array $payments, array $reversals): array
    {
        $totals = [];
        $this->count($totals, $this->systemConfig->getCurrency()->getCode(), 'invoiced', BigInteger::zero());

        foreach (['invoiced' => $invoices, 'received' => $payments, 'reversed' => $reversals] as $column => $rows) {
            foreach ($rows as $row) {
                $this->count($totals, $row['currency'], $column, $row['amount']);
            }
        }

        return $totals;
    }

    /**
     * @param array<string, Totals>|null $groups
     * @param 'invoiced'|'received'|'reversed' $column
     *
     * @param-out non-empty-array<string, Totals> $groups
     */
    private function count(?array &$groups, string $group, string $column, BigInteger $amount): void
    {
        $totals = $groups[$group] ?? ['invoiced' => BigInteger::zero(), 'received' => BigInteger::zero(), 'reversed' => BigInteger::zero(), 'income' => BigInteger::zero()];
        $totals[$column] = $totals[$column]->plus($amount);
        $totals['income'] = $totals['received']->minus($totals['reversed']);
        $groups[$group] = $totals;
    }

    /**
     * Invoices that were sent, by the date on them. Drafts and cancelled invoices do not count.
     *
     * @return list<Row>
     */
    private function invoices(DateTimeImmutable $from, DateTimeImmutable $until): array
    {
        $rows = $this->entityManager->createQueryBuilder()
            ->select('i.id', 'i.invoiceDate AS date', 'i.invoiceId AS number', 'i.total AS amount', 'i.balance', 'i.status', 'c.name AS client', 'c.currencyCode AS currency', 't.name AS type')
            // The applications of a chain share an invoice. They are all of one licence type, so distinct rows are one per invoice.
            ->distinct()
            ->from(Invoice::class, 'i')
            ->join('i.client', 'c')
            ->leftJoin(LicenceApplication::class, 'a', 'WITH', 'a.invoice = i')
            ->leftJoin('a.licenceType', 't')
            ->where('i.invoiceDate >= :from')
            ->andWhere('i.invoiceDate < :until')
            ->andWhere('i.status NOT IN (:not_sent)')
            ->orderBy('i.invoiceDate')
            ->addOrderBy('i.id')
            ->setParameter('from', $from, Types::DATE_IMMUTABLE)
            ->setParameter('until', $until, Types::DATE_IMMUTABLE)
            ->setParameter('not_sent', [InvoiceStatus::New->value, InvoiceStatus::Draft->value, InvoiceStatus::Cancelled->value])
            ->getQuery()
            ->getArrayResult();

        // Drafts, cancelled and paid invoices can all be archived. Only the paid ones were ever owed.
        $rows = array_filter($rows, static fn (array $row): bool => InvoiceStatus::Archived !== $row['status'] || ! self::whole($row['balance'])->isPositive());

        return array_values(array_map(fn (array $row): array => $this->row($row, [['type' => $row['type'] ?? self::OTHER, 'amount' => self::whole($row['amount'])]]), $rows));
    }

    /**
     * @return list<Row>
     */
    private function payments(DateTimeImmutable $from, DateTimeImmutable $until): array
    {
        $rows = $this->received($from, $until)
            ->distinct()
            ->select('p.id', 'v.id AS verification', 'v.verifiedAt AS date', 'p.reference', 'p.totalAmount AS amount', 'p.currencyCode AS currency', 'c.name AS client', 'm.name AS method', 'IDENTITY(p.invoice) AS invoice', 't.name AS type')
            ->join('p.client', 'c')
            ->leftJoin(LicenceApplication::class, 'a', 'WITH', 'a.invoice = p.invoice')
            ->leftJoin('a.licenceType', 't')
            ->orderBy('v.verifiedAt')
            ->addOrderBy('v.id')
            ->getQuery()
            ->getArrayResult();

        [$used, $numbers] = [[], []];

        foreach ($this->received($from, $until)
            ->distinct()
            ->select('p.id', 'l.id AS part', 'l.amount', 't.name AS type')
            ->join(PaymentAllocation::class, 'l', 'WITH', 'l.payment = p')
            ->leftJoin(LicenceApplication::class, 'a', 'WITH', 'a.invoice = l.invoice')
            ->leftJoin('a.licenceType', 't')
            ->orderBy('l.id')
            ->getQuery()
            ->getArrayResult() as $part) {
            $used[(string) $part['id']][] = ['type' => $part['type'] ?? self::OTHER, 'amount' => self::whole($part['amount'])];
        }

        foreach ($this->received($from, $until)->select('p.id', 'r.number')->join(Receipt::class, 'r', 'WITH', 'r.payment = p')->orderBy('r.number')->getQuery()->getArrayResult() as $receipt) {
            $numbers[(string) $receipt['id']][] = $receipt['number'];
        }

        return array_values(array_map(function (array $row) use ($used, $numbers): array {
            $id = (string) $row['id'];
            $row['number'] = implode(', ', array_unique($numbers[$id] ?? []));

            if (null !== $row['invoice']) {
                return $this->row($row, [['type' => $row['type'] ?? self::OTHER, 'amount' => self::whole($row['amount'])]]);
            }

            $parts = $used[$id] ?? [];
            $rest = self::whole($row['amount']);

            foreach ($parts as $part) {
                $rest = $rest->minus($part['amount']);
            }

            return $this->row($row, $rest->isPositive() ? [...$parts, ['type' => self::UNUSED, 'amount' => $rest]] : $parts);
        }, $rows));
    }

    /**
     * @return list<Row>
     */
    private function reversals(DateTimeImmutable $from, DateTimeImmutable $until): array
    {
        $rows = $this->between($this->entityManager->createQueryBuilder(), 'r.reversedAt', $from, $until)
            ->distinct()
            ->select('p.id', 'r.id AS reversal', 'r.reversedAt AS date', 'r.number', 'r.amount', 'r.currency', 'r.reason', 'c.name AS client', 'm.name AS method', 'IDENTITY(p.invoice) AS invoice', 'IDENTITY(r.allocation) AS allocation', 't.name AS type', 'lt.name AS allocated_type')
            ->from(Reversal::class, 'r')
            ->join('r.payment', 'p')
            ->join('p.client', 'c')
            ->leftJoin('p.method', 'm')
            ->leftJoin('r.allocation', 'l')
            ->leftJoin(LicenceApplication::class, 'a', 'WITH', 'a.invoice = p.invoice')
            ->leftJoin('a.licenceType', 't')
            ->leftJoin(LicenceApplication::class, 'la', 'WITH', 'la.invoice = l.invoice')
            ->leftJoin('la.licenceType', 'lt')
            ->andWhere('m.id IS NULL OR m.gatewayName <> :credit')
            ->setParameter('credit', 'credit')
            ->orderBy('r.reversedAt')
            ->addOrderBy('r.id')
            ->getQuery()
            ->getArrayResult();

        return array_values(array_map(fn (array $row): array => $this->row($row, [[
            'type' => $row['allocated_type'] ?? $row['type'] ?? (null === $row['invoice'] && null === $row['allocation'] ? self::UNUSED : self::OTHER),
            'amount' => self::whole($row['amount']),
        ]]), $rows));
    }

    private function received(DateTimeImmutable $from, DateTimeImmutable $until): QueryBuilder
    {
        return $this->between($this->entityManager->createQueryBuilder(), 'v.verifiedAt', $from, $until)
            ->from(PaymentVerification::class, 'v')
            ->join('v.payment', 'p')
            ->leftJoin('p.method', 'm')
            ->andWhere('m.id IS NULL OR m.gatewayName <> :credit')
            ->setParameter('credit', 'credit');
    }

    private function between(QueryBuilder $query, string $field, DateTimeImmutable $from, DateTimeImmutable $until): QueryBuilder
    {
        // The database holds the server's time, without a time zone.
        $server = new DateTimeZone(date_default_timezone_get());

        return $query
            ->where($field . ' >= :from')
            ->andWhere($field . ' < :until')
            ->setParameter('from', $from->setTimezone($server), Types::DATETIME_IMMUTABLE)
            ->setParameter('until', $until->setTimezone($server), Types::DATETIME_IMMUTABLE);
    }

    /**
     * @param array<string, mixed> $row
     * @param list<array{type: string, amount: BigInteger}> $parts
     *
     * @return Row
     */
    private function row(array $row, array $parts): array
    {
        \assert($row['date'] instanceof DateTimeInterface && $row['id'] instanceof Ulid);
        $date = DateTimeImmutable::createFromInterface($row['date']);
        $types = array_unique(array_column($parts, 'type'));

        return [
            // The date on an invoice is only a date; the others are moments.
            'date' => isset($row['balance']) ? $date : $date->setTimezone(new DateTimeZone(self::TIME_ZONE)),
            'number' => (string) $row['number'],
            'client' => (string) $row['client'],
            'currency' => (string) ($row['currency'] ?? $this->systemConfig->getCurrency()->getCode()),
            'amount' => self::whole($row['amount']),
            'id' => $row['id']->toBase58(),
            'type' => 1 === count($types) ? $types[0] : null,
            'method' => $row['method'] ?? null,
            'note' => $row['reason'] ?? $row['reference'] ?? null,
            'parts' => $parts,
        ];
    }

    private static function whole(mixed $amount): BigInteger
    {
        \assert($amount instanceof BigNumber || is_int($amount) || is_string($amount));

        return BigInteger::of($amount);
    }
}
