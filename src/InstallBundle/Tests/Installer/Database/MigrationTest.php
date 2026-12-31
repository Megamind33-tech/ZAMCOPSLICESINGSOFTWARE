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

namespace SolidInvoice\InstallBundle\Tests\Installer\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use PHPUnit\Framework\Attributes\CoversClass;
use SolidInvoice\InstallBundle\Installer\Database\Migration;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use function iterator_to_array;

#[CoversClass(Migration::class)]
final class MigrationTest extends KernelTestCase
{
    public function testAFreshInstallProtectsFinancialRecordsWithTriggers(): void
    {
        $connection = self::getContainer()->get('doctrine')->getConnection();
        self::assertInstanceOf(Connection::class, $connection);
        $platform = $connection->getDatabasePlatform();

        if (! $platform instanceof PostgreSQLPlatform && ! $platform instanceof SQLitePlatform) {
            self::markTestSkipped('The triggers exist on PostgreSQL and SQLite only.');
        }

        $migration = self::getContainer()->get(Migration::class);
        self::assertInstanceOf(Migration::class, $migration);

        // The first run creates the table of executed migrations; emptying it makes the second one fresh.
        iterator_to_array($migration->migrate());
        $this->dropTriggers($connection);
        $connection->executeStatement('DELETE FROM migration_versions');

        iterator_to_array($migration->migrate());

        $protected = $this->protectedTables($connection);

        foreach ([
            'finance_audit_events',
            'finance_payment_verifications',
            'finance_payment_allocations',
            'finance_receipts',
            'finance_reversals',
            'licensing_assessments',
            'licensing_decisions',
            'licensing_issued_documents',
            'payments',
        ] as $table) {
            self::assertContains($table, $protected);
        }
    }

    /**
     * @return list<string>
     */
    private function protectedTables(Connection $connection): array
    {
        $sql = $connection->getDatabasePlatform() instanceof SQLitePlatform
            ? "SELECT DISTINCT tbl_name FROM sqlite_master WHERE type = 'trigger'"
            : 'SELECT DISTINCT tgrelid::regclass::text FROM pg_trigger WHERE NOT tgisinternal';

        return array_values(array_map(strval(...), $connection->fetchFirstColumn($sql)));
    }

    private function dropTriggers(Connection $connection): void
    {
        if ($connection->getDatabasePlatform() instanceof SQLitePlatform) {
            foreach ($connection->fetchFirstColumn("SELECT name FROM sqlite_master WHERE type = 'trigger'") as $name) {
                $connection->executeStatement('DROP TRIGGER ' . $name);
            }

            return;
        }

        foreach ($connection->fetchAllAssociative('SELECT tgname, tgrelid::regclass::text AS tbl FROM pg_trigger WHERE NOT tgisinternal') as $row) {
            $connection->executeStatement('DROP TRIGGER ' . $row['tgname'] . ' ON ' . $row['tbl']);
        }
    }
}
