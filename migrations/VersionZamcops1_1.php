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
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use SolidInvoice\CoreBundle\Doctrine\Migrations\RunsOnFreshInstall;
use SolidInvoice\CoreBundle\Doctrine\Type\BigIntegerType;
use Symfony\Bridge\Doctrine\Types\UlidType;

/**
 * ZAMCOPS financial core: verification, allocations, receipts, reversals, sequences and an
 * append-only audit chain. The immutable tables also get database triggers.
 */
final class VersionZamcops1_1 extends AbstractMigration implements RunsOnFreshInstall
{
    private const array IMMUTABLE = [
        'finance_audit_events',
        'finance_payment_verifications',
        'finance_payment_allocations',
        'finance_receipts',
        'finance_reversals',
    ];

    public function getDescription(): string
    {
        return 'Add the financial core tables (verifications, allocations, receipts, reversals, sequences, audit chain) and make them immutable';
    }

    public function isTransactional(): bool
    {
        return ! $this->platform instanceof AbstractMySQLPlatform && ! $this->platform instanceof OraclePlatform;
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('finance_sequences')) {
            return;
        }

        $sequences = $this->tenantTable($schema, 'finance_sequences');
        $sequences->addColumn('name', Types::STRING, ['length' => 40]);
        $sequences->addColumn('last_value', Types::BIGINT);
        $sequences->addUniqueIndex(['company_id', 'name'], 'uniq_finance_sequence');

        $audit = $this->tenantTable($schema, 'finance_audit_events');
        $audit->addColumn('sequence', Types::BIGINT);
        $audit->addColumn('action', Types::STRING, ['length' => 80]);
        $audit->addColumn('subject_type', Types::STRING, ['length' => 80]);
        $audit->addColumn('subject_id', Types::STRING, ['length' => 40]);
        $audit->addColumn('actor_id', Types::STRING, ['length' => 40]);
        $audit->addColumn('actor_label', Types::STRING, ['length' => 200]);
        $audit->addColumn('payload', Types::JSON);
        $audit->addColumn('previous_hash', Types::STRING, ['length' => 64]);
        $audit->addColumn('hash', Types::STRING, ['length' => 64]);
        $audit->addColumn('occurred_at', Types::DATETIME_IMMUTABLE);
        $audit->addUniqueIndex(['company_id', 'sequence'], 'uniq_finance_audit_seq');
        $audit->addIndex(['company_id', 'subject_type', 'subject_id'], 'idx_finance_audit_subject');

        $verifications = $this->tenantTable($schema, 'finance_payment_verifications');
        $verifications->addColumn('payment_id', UlidType::NAME);
        $verifications->addColumn('method', Types::STRING, ['length' => 30]);
        $verifications->addColumn('evidence_reference', Types::STRING, ['length' => 255]);
        $verifications->addColumn('verified_by_id', Types::STRING, ['length' => 40]);
        $verifications->addColumn('verified_by_label', Types::STRING, ['length' => 200]);
        $verifications->addColumn('verified_at', Types::DATETIME_IMMUTABLE);
        $verifications->addUniqueIndex(['payment_id']);
        $verifications->addForeignKeyConstraint('payments', ['payment_id'], ['id'], ['onDelete' => 'RESTRICT']);

        $allocations = $this->tenantTable($schema, 'finance_payment_allocations');
        $allocations->addColumn('payment_id', UlidType::NAME);
        $allocations->addColumn('invoice_id', UlidType::NAME);
        $allocations->addColumn('amount', BigIntegerType::NAME);
        $allocations->addColumn('currency', Types::STRING, ['length' => 3]);
        $allocations->addColumn('idempotency_key', Types::STRING, ['length' => 100]);
        $allocations->addColumn('allocated_by_id', Types::STRING, ['length' => 40]);
        $allocations->addColumn('allocated_by_label', Types::STRING, ['length' => 200]);
        $allocations->addColumn('allocated_at', Types::DATETIME_IMMUTABLE);
        $allocations->addUniqueIndex(['company_id', 'idempotency_key'], 'uniq_finance_allocation_idempotency');
        $allocations->addIndex(['company_id', 'invoice_id'], 'idx_finance_allocation_invoice');
        $allocations->addIndex(['company_id', 'payment_id'], 'idx_finance_allocation_payment');
        $allocations->addIndex(['payment_id']);
        $allocations->addIndex(['invoice_id']);
        $allocations->addForeignKeyConstraint('payments', ['payment_id'], ['id'], ['onDelete' => 'RESTRICT']);
        $allocations->addForeignKeyConstraint('invoices', ['invoice_id'], ['id'], ['onDelete' => 'RESTRICT']);

        $receipts = $this->tenantTable($schema, 'finance_receipts');
        $receipts->addColumn('payment_id', UlidType::NAME);
        $receipts->addColumn('number', Types::STRING, ['length' => 40]);
        $receipts->addColumn('type', Types::STRING, ['length' => 10]);
        $receipts->addColumn('amount', BigIntegerType::NAME);
        $receipts->addColumn('allocated_total', BigIntegerType::NAME);
        $receipts->addColumn('currency', Types::STRING, ['length' => 3]);
        $receipts->addColumn('issued_by_id', Types::STRING, ['length' => 40]);
        $receipts->addColumn('issued_by_label', Types::STRING, ['length' => 200]);
        $receipts->addColumn('issued_at', Types::DATETIME_IMMUTABLE);
        $receipts->addUniqueIndex(['company_id', 'number'], 'uniq_finance_receipt_number');
        $receipts->addUniqueIndex(['company_id', 'payment_id', 'type', 'allocated_total'], 'uniq_finance_receipt_payment_type');
        $receipts->addIndex(['payment_id']);
        $receipts->addForeignKeyConstraint('payments', ['payment_id'], ['id'], ['onDelete' => 'RESTRICT']);

        $reversals = $this->tenantTable($schema, 'finance_reversals');
        $reversals->addColumn('payment_id', UlidType::NAME);
        $reversals->addColumn('allocation_id', UlidType::NAME, ['notnull' => false]);
        $reversals->addColumn('number', Types::STRING, ['length' => 40]);
        $reversals->addColumn('amount', BigIntegerType::NAME);
        $reversals->addColumn('currency', Types::STRING, ['length' => 3]);
        $reversals->addColumn('reason', Types::TEXT);
        $reversals->addColumn('idempotency_key', Types::STRING, ['length' => 100]);
        $reversals->addColumn('requested_by_id', Types::STRING, ['length' => 40]);
        $reversals->addColumn('requested_by_label', Types::STRING, ['length' => 200]);
        $reversals->addColumn('approved_by_id', Types::STRING, ['length' => 40]);
        $reversals->addColumn('approved_by_label', Types::STRING, ['length' => 200]);
        $reversals->addColumn('reversed_at', Types::DATETIME_IMMUTABLE);
        $reversals->addUniqueIndex(['company_id', 'number'], 'uniq_finance_reversal_number');
        $reversals->addUniqueIndex(['company_id', 'idempotency_key'], 'uniq_finance_reversal_idempotency');
        $reversals->addIndex(['payment_id']);
        $reversals->addIndex(['allocation_id']);
        $reversals->addForeignKeyConstraint('payments', ['payment_id'], ['id'], ['onDelete' => 'RESTRICT']);
        $reversals->addForeignKeyConstraint('finance_payment_allocations', ['allocation_id'], ['id'], ['onDelete' => 'RESTRICT']);
    }

    public function postUp(Schema $schema): void
    {
        if ($this->platform instanceof PostgreSQLPlatform) {
            $this->connection->executeStatement(<<<'SQL'
CREATE OR REPLACE FUNCTION finance_block_mutation() RETURNS trigger AS $$
BEGIN
    RAISE EXCEPTION 'Financial records are immutable (% on %). Record a reversal instead.', TG_OP, TG_TABLE_NAME
        USING ERRCODE = 'integrity_constraint_violation';
END;
$$ LANGUAGE plpgsql
SQL);
            $this->connection->executeStatement(<<<'SQL'
CREATE OR REPLACE FUNCTION finance_protect_confirmed_payment() RETURNS trigger AS $$
BEGIN
    IF OLD.status IN ('captured', 'refunded', 'credit', 'cancelled') THEN
        RAISE EXCEPTION 'A confirmed payment cannot be deleted. Reverse it instead.'
            USING ERRCODE = 'integrity_constraint_violation';
    END IF;

    RETURN OLD;
END;
$$ LANGUAGE plpgsql
SQL);

            foreach (self::IMMUTABLE as $table) {
                $this->connection->executeStatement(sprintf('DROP TRIGGER IF EXISTS %1$s_immutable ON %1$s', $table));
                $this->connection->executeStatement(sprintf('CREATE TRIGGER %1$s_immutable BEFORE UPDATE OR DELETE ON %1$s FOR EACH ROW EXECUTE FUNCTION finance_block_mutation()', $table));
            }

            $this->connection->executeStatement('DROP TRIGGER IF EXISTS payments_protect_confirmed ON payments');
            $this->connection->executeStatement('CREATE TRIGGER payments_protect_confirmed BEFORE DELETE ON payments FOR EACH ROW EXECUTE FUNCTION finance_protect_confirmed_payment()');

            return;
        }

        if ($this->platform instanceof SQLitePlatform) {
            foreach (self::IMMUTABLE as $table) {
                foreach (['UPDATE', 'DELETE'] as $operation) {
                    $this->connection->executeStatement(sprintf(
                        "CREATE TRIGGER IF NOT EXISTS %1\$s_no_%2\$s BEFORE %3\$s ON %1\$s BEGIN SELECT RAISE(ABORT, 'Financial records are immutable. Record a reversal instead.'); END",
                        $table,
                        strtolower($operation),
                        $operation,
                    ));
                }
            }

            $this->connection->executeStatement("CREATE TRIGGER IF NOT EXISTS payments_protect_confirmed BEFORE DELETE ON payments WHEN OLD.status IN ('captured', 'refunded', 'credit', 'cancelled') BEGIN SELECT RAISE(ABORT, 'A confirmed payment cannot be deleted. Reverse it instead.'); END");
        }
    }

    public function preDown(Schema $schema): void
    {
        if ($this->platform instanceof PostgreSQLPlatform) {
            $this->connection->executeStatement('DROP TRIGGER IF EXISTS payments_protect_confirmed ON payments');

            foreach (self::IMMUTABLE as $table) {
                $this->connection->executeStatement(sprintf('DROP TRIGGER IF EXISTS %1$s_immutable ON %1$s', $table));
            }

            $this->connection->executeStatement('DROP FUNCTION IF EXISTS finance_protect_confirmed_payment()');
            $this->connection->executeStatement('DROP FUNCTION IF EXISTS finance_block_mutation()');
        } elseif ($this->platform instanceof SQLitePlatform) {
            $this->connection->executeStatement('DROP TRIGGER IF EXISTS payments_protect_confirmed');

            foreach (self::IMMUTABLE as $table) {
                $this->connection->executeStatement(sprintf('DROP TRIGGER IF EXISTS %s_no_update', $table));
                $this->connection->executeStatement(sprintf('DROP TRIGGER IF EXISTS %s_no_delete', $table));
            }
        }
    }

    public function down(Schema $schema): void
    {
        foreach (['finance_reversals', 'finance_receipts', 'finance_payment_allocations', 'finance_payment_verifications', 'finance_audit_events', 'finance_sequences'] as $table) {
            if ($schema->hasTable($table)) {
                $schema->dropTable($table);
            }
        }
    }

    private function tenantTable(Schema $schema, string $name): Table
    {
        $table = $schema->createTable($name);

        $table->addColumn('id', UlidType::NAME);
        $table->addColumn('company_id', UlidType::NAME);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['company_id']);
        $table->addForeignKeyConstraint('companies', ['company_id'], ['id'], ['onDelete' => 'CASCADE']);

        return $table;
    }
}
