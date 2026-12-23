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
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Bridge\Doctrine\Types\UlidType;

/**
 * Chains of shops: each shop is a client of its own that belongs to the client who is the head office.
 */
final class VersionZamcops1_10 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add chains of shops';
    }

    public function isTransactional(): bool
    {
        return ! $this->platform instanceof AbstractMySQLPlatform && ! $this->platform instanceof OraclePlatform;
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable('clients');
        $table->addColumn('chain_id', UlidType::NAME, ['notnull' => false]);
        $table->addColumn('chain_billing', Types::STRING, ['length' => 20, 'notnull' => false]);
        $table->addIndex(['chain_id'], 'IDX_C82E74966C2F62');
        $table->addForeignKeyConstraint('clients', ['chain_id'], ['id'], ['onDelete' => 'SET NULL'], 'FK_C82E74966C2F62');
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('clients');
        $table->removeForeignKey('FK_C82E74966C2F62');
        $table->dropIndex('IDX_C82E74966C2F62');
        $table->dropColumn('chain_id');
        $table->dropColumn('chain_billing');
    }
}
