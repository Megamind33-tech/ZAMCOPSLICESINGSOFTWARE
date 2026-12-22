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
use SolidInvoice\CoreBundle\Doctrine\Type\BigIntegerType;
use Symfony\Bridge\Doctrine\Types\UlidType;

/**
 * Requests to reverse a payment, which a second person approves or refuses.
 */
final class VersionZamcops1_7 extends AbstractMigration
{
    private const string TABLE = 'finance_reversal_requests';

    public function getDescription(): string
    {
        return 'Add requests to reverse a payment';
    }

    public function isTransactional(): bool
    {
        return ! $this->platform instanceof AbstractMySQLPlatform && ! $this->platform instanceof OraclePlatform;
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable(self::TABLE)) {
            return;
        }

        $table = $schema->createTable(self::TABLE);
        $table->addColumn('id', UlidType::NAME);
        $table->addColumn('company_id', UlidType::NAME);
        $table->addColumn('payment_id', UlidType::NAME);
        $table->addColumn('allocation_id', UlidType::NAME, ['notnull' => false]);
        $table->addColumn('amount', BigIntegerType::NAME);
        $table->addColumn('currency', Types::STRING, ['length' => 3]);
        $table->addColumn('reason', Types::TEXT);
        $table->addColumn('status', Types::STRING, ['length' => 10]);
        $table->addColumn('requested_by_id', Types::STRING, ['length' => 40]);
        $table->addColumn('requested_by_label', Types::STRING, ['length' => 200]);
        $table->addColumn('asked_at', Types::DATETIME_IMMUTABLE);
        $table->addColumn('decided_by_label', Types::STRING, ['length' => 200, 'notnull' => false]);
        $table->addColumn('decided_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['company_id']);
        $table->addIndex(['payment_id']);
        $table->addIndex(['allocation_id']);
        $table->addIndex(['company_id', 'status'], 'idx_finance_reversal_request_status');
        $table->addForeignKeyConstraint('companies', ['company_id'], ['id'], ['onDelete' => 'CASCADE']);
        $table->addForeignKeyConstraint('payments', ['payment_id'], ['id'], ['onDelete' => 'RESTRICT']);
        $table->addForeignKeyConstraint('finance_payment_allocations', ['allocation_id'], ['id'], ['onDelete' => 'RESTRICT']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable(self::TABLE);
    }
}
