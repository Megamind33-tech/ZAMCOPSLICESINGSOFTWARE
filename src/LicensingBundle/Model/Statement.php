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

namespace SolidInvoice\LicensingBundle\Model;

use DateTimeImmutable;
use DateTimeZone;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\LicensingBundle\Report\IncomeReport;
use Symfony\Component\Uid\Ulid;
use function checkdate;
use function explode;
use function max;
use function min;
use function preg_match;

/**
 * Which statement: the client, and the first and last day on it. It is not stored. What is on it is worked out
 * from the records each time, so it has the id of the client.
 */
final readonly class Statement
{
    private function __construct(
        private Client $client,
        public DateTimeImmutable $from,
        public DateTimeImmutable $until,
    ) {
    }

    /**
     * Without dates it covers this year. It never goes past today.
     */
    public static function of(Client $client, DateTimeImmutable $now, ?string $from = null, ?string $until = null): self
    {
        $today = $now->setTimezone(new DateTimeZone(IncomeReport::TIME_ZONE))->setTime(0, 0);
        $first = min(self::day($from) ?? $today->modify('first day of january'), $today);
        $last = min(self::day($until) ?? $today, $today);

        return new self($client, min($first, $last), max($first, $last));
    }

    public function getClient(): Client
    {
        return $this->client;
    }

    public function getId(): ?Ulid
    {
        return $this->client->getId();
    }

    public function getCompany(): Company
    {
        return $this->client->getCompany();
    }

    /**
     * @return array{from: string, until: string}
     */
    public function period(): array
    {
        return ['from' => $this->from->format('Y-m-d'), 'until' => $this->until->format('Y-m-d')];
    }

    private static function day(?string $date): ?DateTimeImmutable
    {
        if (1 !== preg_match('/^20\d\d-\d\d-\d\d$/', (string) $date)) {
            return null;
        }

        [$year, $month, $day] = explode('-', (string) $date);

        return checkdate((int) $month, (int) $day, (int) $year) ? new DateTimeImmutable((string) $date, new DateTimeZone(IncomeReport::TIME_ZONE)) : null;
    }
}
