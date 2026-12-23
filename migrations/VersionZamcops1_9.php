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
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Bridge\Doctrine\Types\UlidType;

/**
 * The officer who looks after a client. Existing clients have none until management chooses one.
 */
final class VersionZamcops1_9 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the officer who looks after a client';
    }

    public function isTransactional(): bool
    {
        return ! $this->platform instanceof AbstractMySQLPlatform && ! $this->platform instanceof OraclePlatform;
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable('clients');
        $table->addColumn('officer_id', UlidType::NAME, ['notnull' => false]);
        $table->addIndex(['company_id', 'officer_id'], 'idx_clients_officer');
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('clients');
        $table->dropIndex('idx_clients_officer');
        $table->dropColumn('officer_id');
    }
}
