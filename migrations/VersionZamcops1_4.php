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
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Bridge\Doctrine\Types\UlidType;

/**
 * Staff roles on company memberships. The owner of each company, or else its longest-standing
 * member, becomes its administrator, who then gives out the other roles.
 */
final class VersionZamcops1_4 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add staff roles to company memberships';
    }

    public function isTransactional(): bool
    {
        return ! $this->platform instanceof AbstractMySQLPlatform && ! $this->platform instanceof OraclePlatform;
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable('user_company');

        if (! $table->hasColumn('staff_roles')) {
            $table->addColumn('staff_roles', Types::JSON, ['notnull' => false]);
        }
    }

    public function postUp(Schema $schema): void
    {
        $ulid = Type::getType(UlidType::NAME);
        $first = [];
        $administered = [];

        foreach ($this->connection->fetchAllAssociative('SELECT m.id, m.company_id, m.staff_roles FROM user_company m INNER JOIN companies c ON c.id = m.company_id ORDER BY CASE WHEN m.user_id = c.owner_id THEN 0 ELSE 1 END, m.created_at, m.id') as $row) {
            $company = (string) $ulid->convertToPHPValue($row['company_id'], $this->platform);
            $first[$company] ??= $ulid->convertToPHPValue($row['id'], $this->platform);

            if (str_contains((string) $row['staff_roles'], 'STAFF_ADMINISTRATOR')) {
                $administered[$company] = true;
            }
        }

        foreach (array_diff_key($first, $administered) as $id) {
            $this->connection->update('user_company', ['staff_roles' => ['STAFF_ADMINISTRATOR']], ['id' => $id], ['staff_roles' => Types::JSON, 'id' => UlidType::NAME]);
        }
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('user_company')->dropColumn('staff_roles');
    }
}
