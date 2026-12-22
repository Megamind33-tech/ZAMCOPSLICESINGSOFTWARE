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

/**
 * A place for the key of a payment provider that is encrypted, unlike the rest of its configuration.
 */
final class VersionZamcops1_6 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the key of a payment provider encrypted';
    }

    public function isTransactional(): bool
    {
        return ! $this->platform instanceof AbstractMySQLPlatform && ! $this->platform instanceof OraclePlatform;
    }

    public function up(Schema $schema): void
    {
        $methods = $schema->getTable('payment_methods');

        if (! $methods->hasColumn('api_token')) {
            $methods->addColumn('api_token', Types::BLOB, ['notnull' => false]);
        }
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('payment_methods')->dropColumn('api_token');
    }
}
