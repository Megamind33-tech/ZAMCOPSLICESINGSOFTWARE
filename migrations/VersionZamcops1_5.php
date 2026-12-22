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

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use function sprintf;

/**
 * Tariffs: rates on licence types, answers on applications, and the breakdown of each assessed fee.
 * `zamcops:tariffs:install` then adds the tariffs themselves.
 */
final class VersionZamcops1_5 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Work out licence fees from tariffs';
    }

    public function isTransactional(): bool
    {
        return ! $this->platform instanceof AbstractMySQLPlatform && ! $this->platform instanceof OraclePlatform;
    }

    public function up(Schema $schema): void
    {
        $types = $schema->getTable('licensing_licence_types');

        if ($types->hasColumn('tariff')) {
            return;
        }

        $types->addColumn('tariff', Types::STRING, ['length' => 20, 'notnull' => false]);
        $types->addColumn('rates', Types::JSON, ['notnull' => false]);
        $types->addColumn('price_index', Types::INTEGER, ['default' => 10_000]);
        $schema->getTable('licensing_applications')->addColumn('answers', Types::JSON, ['notnull' => false]);
        $schema->getTable('licensing_assessments')->addColumn('answers', Types::JSON, ['notnull' => false]);
        $schema->getTable('licensing_assessments')->addColumn('breakdown', Types::JSON, ['notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        foreach (['tariff', 'rates', 'price_index'] as $column) {
            $schema->getTable('licensing_licence_types')->dropColumn($column);
        }

        $schema->getTable('licensing_applications')->dropColumn('answers');
        $schema->getTable('licensing_assessments')->dropColumn('answers');
        $schema->getTable('licensing_assessments')->dropColumn('breakdown');
    }

    /**
     * SQLite drops a column by making the table anew, which loses the triggers of VersionZamcops1_2.
     */
    public function postDown(Schema $schema): void
    {
        if (! $this->platform instanceof SQLitePlatform) {
            return;
        }

        foreach (['update', 'delete'] as $operation) {
            $this->connection->executeStatement(sprintf(
                "CREATE TRIGGER IF NOT EXISTS licensing_assessments_no_%1\$s BEFORE %1\$s ON licensing_assessments BEGIN SELECT RAISE(ABORT, 'Licensing decisions are immutable.'); END",
                $operation,
            ));
        }
    }
}
