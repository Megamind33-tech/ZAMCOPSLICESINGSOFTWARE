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
use DateTimeZone;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\FinanceBundle\Entity\PaymentVerification;
use SolidInvoice\FinanceBundle\Entity\Reversal;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\SettingsBundle\SystemConfig;
use Symfony\Component\Uid\Ulid;
use function date_default_timezone_get;
use function strcasecmp;
use function uasort;

/**
 * What was collected from each client, and so by the officer who looks after them.
 *
 * Money counts as in {@see IncomeReport}: once it is confirmed, less what was reversed, and without
 * payments from a client's credit. It goes with the client: another officer takes over the amounts too.
 *
 * @phpstan-type Sums array{month: BigInteger, total: BigInteger, owed: BigInteger}
 * @phpstan-type ClientRow array{id: string, name: string, officer: ?string, sums: array<string, Sums>}
 * @phpstan-type Group array{clients: array<string, ClientRow>, sums: array<string, Sums>}
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\OwnClientsTest
 */
final readonly class OfficerCollections
{
    /** Stands for clients that no officer looks after. */
    public const string NOBODY = 'nobody';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private SystemConfig $systemConfig,
    ) {
    }

    /**
     * @return Group
     */
    public function of(Ulid $officer): array
    {
        return $this->all()[$officer->toBase58()] ?? ['clients' => [], 'sums' => [$this->currency(null) => $this->nothing()]];
    }

    /**
     * @return array<string, Group> by the id of the officer
     */
    public function all(): array
    {
        $filters = $this->entityManager->getFilters();
        $suspend = $filters->isEnabled('archivable');

        // Money from a client who was archived since was collected all the same.
        if ($suspend) {
            $filters->suspend('archivable');
        }

        try {
            return $this->groups($this->clients());
        } finally {
            if ($suspend) {
                $filters->restore('archivable');
            }
        }
    }

    /**
     * @param array<string, ClientRow> $clients
     *
     * @return array<string, Group>
     */
    private function groups(array $clients): array
    {
        $groups = [];

        foreach ($clients as $id => $client) {
            $officer = $client['officer'] ?? self::NOBODY;
            $groups[$officer]['clients'][$id] = $client;
            $groups[$officer]['sums'] ??= [$this->currency(null) => $this->nothing()];

            foreach ($client['sums'] as $currency => $sums) {
                foreach ($sums as $column => $amount) {
                    $groups[$officer]['sums'][$currency] ??= $this->nothing();
                    $groups[$officer]['sums'][$currency][$column] = $groups[$officer]['sums'][$currency][$column]->plus($amount);
                }
            }
        }

        return $groups;
    }

    /**
     * @return array<string, ClientRow>
     */
    private function clients(): array
    {
        /** @var array<string, ClientRow> $clients */
        $clients = [];

        foreach ($this->entityManager->createQueryBuilder()->select('c.id', 'c.name', 'c.officerId')->from(Client::class, 'c')->getQuery()->getArrayResult() as $row) {
            $id = (string) $row['id']->toBase58();
            $clients[$id] = ['id' => $id, 'name' => (string) $row['name'], 'officer' => $row['officerId']?->toBase58(), 'sums' => []];
        }

        // The database holds the server's time, without a time zone.
        $month = new DateTimeImmutable('first day of this month midnight', new DateTimeZone(IncomeReport::TIME_ZONE))->setTimezone(new DateTimeZone(date_default_timezone_get()));

        foreach (['total' => null, 'month' => $month] as $column => $since) {
            $this->add($clients, $column, $this->since($this->received(), 'v.verifiedAt', $since), 1);
            $this->add($clients, $column, $this->since($this->reversed(), 'r.reversedAt', $since), -1);
        }

        $this->add($clients, 'owed', $this->owed(), 1);
        uasort($clients, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $clients;
    }

    /**
     * @param array<string, ClientRow> $clients
     * @param 'month'|'total'|'owed' $column
     *
     * @param-out array<string, ClientRow> $clients
     */
    private function add(array &$clients, string $column, QueryBuilder $query, int $sign): void
    {
        foreach ($query->getQuery()->getArrayResult() as $row) {
            $id = (string) $row['id']->toBase58();
            $currency = $this->currency($row['currency']);

            if (isset($clients[$id])) {
                $clients[$id]['sums'][$currency] ??= $this->nothing();
                $clients[$id]['sums'][$currency][$column] = $clients[$id]['sums'][$currency][$column]->plus(BigInteger::of((string) $row['amount'])->multipliedBy($sign));
            }
        }
    }

    private function received(): QueryBuilder
    {
        return $this->money()
            ->select('c.id', 'p.currencyCode AS currency', 'SUM(p.totalAmount) AS amount')
            ->from(PaymentVerification::class, 'v')
            ->join('v.payment', 'p')
            ->join('p.client', 'c')
            ->leftJoin('p.method', 'm')
            ->groupBy('c.id')
            ->addGroupBy('p.currencyCode');
    }

    private function reversed(): QueryBuilder
    {
        return $this->money()
            ->select('c.id', 'r.currency', 'SUM(r.amount) AS amount')
            ->from(Reversal::class, 'r')
            ->join('r.payment', 'p')
            ->join('p.client', 'c')
            ->leftJoin('p.method', 'm')
            ->groupBy('c.id')
            ->addGroupBy('r.currency');
    }

    private function money(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->where('m.id IS NULL OR m.gatewayName <> :credit')
            ->setParameter('credit', 'credit');
    }

    private function since(QueryBuilder $query, string $field, ?DateTimeImmutable $since): QueryBuilder
    {
        return $since instanceof DateTimeImmutable
            ? $query->andWhere($field . ' >= :since')->setParameter('since', $since, Types::DATETIME_IMMUTABLE)
            : $query;
    }

    private function owed(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select('c.id', 'c.currencyCode AS currency', 'SUM(i.balance) AS amount')
            ->from(Invoice::class, 'i')
            ->join('i.client', 'c')
            ->where('i.status IN (:open)')
            ->andWhere('i.archived IS NULL OR i.archived = false')
            ->setParameter('open', [InvoiceStatus::Pending->value, InvoiceStatus::Overdue->value])
            ->groupBy('c.id')
            ->addGroupBy('c.currencyCode');
    }

    private function currency(?string $code): string
    {
        return $code ?? $this->systemConfig->getCurrency()->getCode();
    }

    /**
     * @return Sums
     */
    private function nothing(): array
    {
        return ['month' => BigInteger::zero(), 'total' => BigInteger::zero(), 'owed' => BigInteger::zero()];
    }
}
