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
 * ZAMCOPS licensing workflow: licence types, applications, assessments, decisions, licences and
 * customisable document templates. Assessments and decisions are insert-only.
 */
final class VersionZamcops1_2 extends AbstractMigration implements RunsOnFreshInstall
{
    private const array IMMUTABLE = ['licensing_assessments', 'licensing_decisions'];

    public function getDescription(): string
    {
        return 'Add the licensing workflow tables and document templates';
    }

    public function isTransactional(): bool
    {
        return ! $this->platform instanceof AbstractMySQLPlatform && ! $this->platform instanceof OraclePlatform;
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('licensing_licence_types')) {
            return;
        }

        $types = $this->tenantTable($schema, 'licensing_licence_types');
        $types->addColumn('code', Types::STRING, ['length' => 20]);
        $types->addColumn('name', Types::STRING, ['length' => 150]);
        $types->addColumn('currency', Types::STRING, ['length' => 3]);
        $types->addColumn('base_fee', BigIntegerType::NAME);
        $types->addColumn('unit_fee', BigIntegerType::NAME);
        $types->addColumn('unit_label', Types::STRING, ['length' => 40]);
        $types->addColumn('validity_months', Types::INTEGER);
        $types->addColumn('payment_required_before_issue', Types::BOOLEAN);
        $types->addColumn('active', Types::BOOLEAN);
        $types->addUniqueIndex(['company_id', 'code'], 'uniq_licence_type_code');

        $licences = $this->tenantTable($schema, 'licensing_licences');
        $applications = $this->tenantTable($schema, 'licensing_applications');

        $applications->addColumn('number', Types::STRING, ['length' => 40]);
        $applications->addColumn('client_id', UlidType::NAME);
        $applications->addColumn('licence_type_id', UlidType::NAME);
        $applications->addColumn('units', Types::INTEGER);
        $applications->addColumn('status', Types::STRING, ['length' => 20]);
        $applications->addColumn('invoice_id', UlidType::NAME, ['notnull' => false]);
        $applications->addColumn('renews_licence_id', UlidType::NAME, ['notnull' => false]);
        $applications->addColumn('submitted_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $applications->addUniqueIndex(['company_id', 'number'], 'uniq_licence_application_number');
        $applications->addIndex(['client_id']);
        $applications->addIndex(['licence_type_id']);
        $applications->addIndex(['invoice_id']);
        $applications->addIndex(['renews_licence_id']);
        $applications->addForeignKeyConstraint('clients', ['client_id'], ['id'], ['onDelete' => 'RESTRICT']);
        $applications->addForeignKeyConstraint('licensing_licence_types', ['licence_type_id'], ['id'], ['onDelete' => 'RESTRICT']);
        $applications->addForeignKeyConstraint('invoices', ['invoice_id'], ['id'], ['onDelete' => 'RESTRICT']);
        $applications->addForeignKeyConstraint('licensing_licences', ['renews_licence_id'], ['id'], ['onDelete' => 'RESTRICT']);

        $licences->addColumn('number', Types::STRING, ['length' => 40]);
        $licences->addColumn('verification_code', Types::STRING, ['length' => 32]);
        $licences->addColumn('application_id', UlidType::NAME);
        $licences->addColumn('client_id', UlidType::NAME);
        $licences->addColumn('licence_type_id', UlidType::NAME);
        $licences->addColumn('units', Types::INTEGER);
        $licences->addColumn('status', Types::STRING, ['length' => 20]);
        $licences->addColumn('valid_from', Types::DATE_IMMUTABLE);
        $licences->addColumn('valid_until', Types::DATE_IMMUTABLE);
        $licences->addColumn('issued_by_id', Types::STRING, ['length' => 40]);
        $licences->addColumn('issued_by_label', Types::STRING, ['length' => 200]);
        $licences->addColumn('issued_at', Types::DATETIME_IMMUTABLE);
        $licences->addUniqueIndex(['company_id', 'number'], 'uniq_licence_number');
        $licences->addUniqueIndex(['company_id', 'verification_code'], 'uniq_licence_verification_code');
        $licences->addUniqueIndex(['application_id'], 'UNIQ_808DAC153E030ACD');
        $licences->addIndex(['client_id']);
        $licences->addIndex(['licence_type_id']);
        $licences->addForeignKeyConstraint('licensing_applications', ['application_id'], ['id'], ['onDelete' => 'RESTRICT']);
        $licences->addForeignKeyConstraint('clients', ['client_id'], ['id'], ['onDelete' => 'RESTRICT']);
        $licences->addForeignKeyConstraint('licensing_licence_types', ['licence_type_id'], ['id'], ['onDelete' => 'RESTRICT']);

        $assessments = $this->tenantTable($schema, 'licensing_assessments');
        $assessments->addColumn('application_id', UlidType::NAME);
        $assessments->addColumn('assessor_id', Types::STRING, ['length' => 40]);
        $assessments->addColumn('assessor_label', Types::STRING, ['length' => 200]);
        $assessments->addColumn('verified_units', Types::INTEGER);
        $assessments->addColumn('recommended', Types::BOOLEAN);
        $assessments->addColumn('notes', Types::TEXT);
        $assessments->addColumn('base_fee', BigIntegerType::NAME);
        $assessments->addColumn('unit_fee', BigIntegerType::NAME);
        $assessments->addColumn('total_fee', BigIntegerType::NAME);
        $assessments->addColumn('currency', Types::STRING, ['length' => 3]);
        $assessments->addColumn('assessed_at', Types::DATETIME_IMMUTABLE);
        $assessments->addUniqueIndex(['application_id'], 'UNIQ_A3046C6F3E030ACD');
        $assessments->addForeignKeyConstraint('licensing_applications', ['application_id'], ['id'], ['onDelete' => 'RESTRICT']);

        $decisions = $this->tenantTable($schema, 'licensing_decisions');
        $decisions->addColumn('application_id', UlidType::NAME);
        $decisions->addColumn('approved', Types::BOOLEAN);
        $decisions->addColumn('reason', Types::TEXT);
        $decisions->addColumn('decided_by_id', Types::STRING, ['length' => 40]);
        $decisions->addColumn('decided_by_label', Types::STRING, ['length' => 200]);
        $decisions->addColumn('decided_at', Types::DATETIME_IMMUTABLE);
        $decisions->addUniqueIndex(['application_id'], 'UNIQ_E8D08BFD3E030ACD');
        $decisions->addForeignKeyConstraint('licensing_applications', ['application_id'], ['id'], ['onDelete' => 'RESTRICT']);

        $templates = $this->tenantTable($schema, 'licensing_document_templates');
        $templates->addColumn('kind', Types::STRING, ['length' => 20]);
        $templates->addColumn('version', Types::INTEGER);
        $templates->addColumn('settings', Types::JSON);
        $templates->addColumn('active', Types::BOOLEAN);
        $templates->addColumn('created_by', Types::STRING, ['length' => 200]);
        $templates->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $templates->addUniqueIndex(['company_id', 'kind', 'version'], 'uniq_document_template_version');
    }

    public function postUp(Schema $schema): void
    {
        if ($this->platform instanceof PostgreSQLPlatform) {
            // finance_block_mutation() is created by VersionZamcops1_1.
            foreach (self::IMMUTABLE as $table) {
                $this->connection->executeStatement(sprintf('DROP TRIGGER IF EXISTS %1$s_immutable ON %1$s', $table));
                $this->connection->executeStatement(sprintf('CREATE TRIGGER %1$s_immutable BEFORE UPDATE OR DELETE ON %1$s FOR EACH ROW EXECUTE FUNCTION finance_block_mutation()', $table));
            }
        } elseif ($this->platform instanceof SQLitePlatform) {
            foreach (self::IMMUTABLE as $table) {
                foreach (['UPDATE', 'DELETE'] as $operation) {
                    $this->connection->executeStatement(sprintf(
                        "CREATE TRIGGER IF NOT EXISTS %1\$s_no_%2\$s BEFORE %3\$s ON %1\$s BEGIN SELECT RAISE(ABORT, 'Licensing decisions are immutable.'); END",
                        $table,
                        strtolower($operation),
                        $operation,
                    ));
                }
            }
        }
    }

    public function preDown(Schema $schema): void
    {
        foreach (self::IMMUTABLE as $table) {
            if ($this->platform instanceof PostgreSQLPlatform) {
                $this->connection->executeStatement(sprintf('DROP TRIGGER IF EXISTS %1$s_immutable ON %1$s', $table));
            } elseif ($this->platform instanceof SQLitePlatform) {
                $this->connection->executeStatement(sprintf('DROP TRIGGER IF EXISTS %s_no_update', $table));
                $this->connection->executeStatement(sprintf('DROP TRIGGER IF EXISTS %s_no_delete', $table));
            }
        }
    }

    public function down(Schema $schema): void
    {
        foreach (['licensing_document_templates', 'licensing_decisions', 'licensing_assessments', 'licensing_licences', 'licensing_applications', 'licensing_licence_types'] as $table) {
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
