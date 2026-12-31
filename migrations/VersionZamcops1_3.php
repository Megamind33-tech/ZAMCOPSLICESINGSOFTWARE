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
use Symfony\Bridge\Doctrine\Types\UlidType;

/**
 * The PDF issued with each licence and receipt: template version, printed facts, private storage
 * path and hash. Insert-only.
 */
final class VersionZamcops1_3 extends AbstractMigration implements RunsOnFreshInstall
{
    private const array IMMUTABLE = ['licensing_issued_documents'];

    public function getDescription(): string
    {
        return 'Add the register of issued licence and receipt documents';
    }

    public function isTransactional(): bool
    {
        return ! $this->platform instanceof AbstractMySQLPlatform && ! $this->platform instanceof OraclePlatform;
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('licensing_issued_documents')) {
            return;
        }

        $documents = $this->tenantTable($schema, 'licensing_issued_documents');
        $documents->addColumn('kind', Types::STRING, ['length' => 20]);
        $documents->addColumn('number', Types::STRING, ['length' => 40]);
        $documents->addColumn('verification_code', Types::STRING, ['length' => 32]);
        $documents->addColumn('licence_id', UlidType::NAME, ['notnull' => false]);
        $documents->addColumn('receipt_id', UlidType::NAME, ['notnull' => false]);
        $documents->addColumn('template_version', Types::INTEGER);
        $documents->addColumn('facts', Types::JSON);
        $documents->addColumn('storage_path', Types::STRING, ['length' => 120]);
        $documents->addColumn('sha256', Types::STRING, ['length' => 64]);
        $documents->addColumn('issued_at', Types::DATETIME_IMMUTABLE);
        $documents->addUniqueIndex(['company_id', 'verification_code'], 'uniq_issued_document_code');
        $documents->addUniqueIndex(['licence_id'], 'UNIQ_E3D4711B26EF07C9');
        $documents->addUniqueIndex(['receipt_id'], 'UNIQ_E3D4711B2B5CA896');
        $documents->addForeignKeyConstraint('licensing_licences', ['licence_id'], ['id'], ['onDelete' => 'RESTRICT']);
        $documents->addForeignKeyConstraint('finance_receipts', ['receipt_id'], ['id'], ['onDelete' => 'RESTRICT']);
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
                        "CREATE TRIGGER IF NOT EXISTS %1\$s_no_%2\$s BEFORE %3\$s ON %1\$s BEGIN SELECT RAISE(ABORT, 'Issued documents are immutable.'); END",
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
        if ($schema->hasTable('licensing_issued_documents')) {
            $schema->dropTable('licensing_issued_documents');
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
