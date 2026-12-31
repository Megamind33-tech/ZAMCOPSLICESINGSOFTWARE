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

namespace SolidInvoice\CoreBundle\Tests\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\VersionZamcops1_11;
use Psr\Log\NullLogger;
use SolidInvoice\CoreBundle\Test\Factory\CompanyFactory;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Runs against whichever engine the suite is on, so db-tests.yml covers MySQL, MariaDB and PostgreSQL.
 */
final class VersionZamcops1_11Test extends KernelTestCase
{
    use EnsureApplicationInstalled;

    public function testAddsTheSignatureSettingsOnceToEveryCompany(): void
    {
        $other = CompanyFactory::createOne();
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        // As if these companies predate the settings.
        $connection->executeStatement("DELETE FROM app_config WHERE setting_key LIKE 'licensing/%'");

        $this->migrate($connection);
        $this->migrate($connection);

        foreach ([$this->company->getId(), $other->getId()] as $companyId) {
            self::assertSame(
                ['licensing/signatures/general_manager', 'licensing/signatures/pacra_copyright_administrator'],
                $connection->fetchFirstColumn(
                    "SELECT setting_key FROM app_config WHERE company_id = ? AND setting_key LIKE 'licensing/%' ORDER BY setting_key",
                    [$companyId],
                    [UlidType::NAME],
                ),
            );
        }
    }

    private function migrate(Connection $connection): void
    {
        $migration = new VersionZamcops1_11($connection, new NullLogger());
        $migration->up(new Schema());

        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    }
}
