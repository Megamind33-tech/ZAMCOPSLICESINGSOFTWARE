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

final class VersionZamcops1_15 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the staff roles chosen when somebody is invited';
    }

    public function isTransactional(): bool
    {
        return ! $this->platform instanceof AbstractMySQLPlatform && ! $this->platform instanceof OraclePlatform;
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable('user_invitations');

        if (! $table->hasColumn('staff_roles')) {
            $table->addColumn('staff_roles', Types::JSON, ['notnull' => false]);
        }
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('user_invitations')->dropColumn('staff_roles');
    }
}
