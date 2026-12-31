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

final class VersionZamcops1_12 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record when an invoice payment link was opened';
    }

    public function isTransactional(): bool
    {
        return ! $this->platform instanceof AbstractMySQLPlatform && ! $this->platform instanceof OraclePlatform;
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable('invoices');

        if (! $table->hasColumn('pay_link_opened')) {
            $table->addColumn('pay_link_opened', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
            $table->addColumn('pay_link_opens', Types::INTEGER, ['default' => 0]);
        }
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('invoices');

        if ($table->hasColumn('pay_link_opened')) {
            $table->dropColumn('pay_link_opened');
            $table->dropColumn('pay_link_opens');
        }
    }
}
