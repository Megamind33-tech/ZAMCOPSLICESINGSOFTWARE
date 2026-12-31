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

use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use SolidInvoice\CoreBundle\Form\Type\ImageUploadType;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Uid\Ulid;
use function array_diff;

/**
 * Settings to upload the signatures that are printed on a licence.
 */
final class VersionZamcops1_11 extends AbstractMigration
{
    private const array SETTINGS = [
        'licensing/signatures/general_manager' => 'settings.description.licensing.general_manager',
        'licensing/signatures/pacra_copyright_administrator' => 'settings.description.licensing.pacra',
    ];

    public function getDescription(): string
    {
        return 'Add the signature settings for licences';
    }

    /**
     * @throws Exception
     */
    public function up(Schema $schema): void
    {
        $companyIds = $this->connection->createQueryBuilder()->select('id')->from('companies')->executeQuery()->fetchFirstColumn();

        foreach (self::SETTINGS as $key => $description) {
            $existing = $this->connection->createQueryBuilder()
                ->select('company_id')
                ->from('app_config')
                ->where('setting_key = :setting_key')
                ->setParameter('setting_key', $key)
                ->executeQuery()
                ->fetchFirstColumn();

            foreach (array_diff($companyIds, $existing) as $companyId) {
                $insert = $this->connection->createQueryBuilder()
                    ->insert('app_config')
                    ->values([
                        'id' => ':id',
                        'company_id' => ':company_id',
                        'setting_key' => ':setting_key',
                        'description' => ':description',
                        'field_type' => ':field_type',
                    ])
                    // Unqualified, the ULIDs bind as text and PostgreSQL rejects the raw bytes as invalid UTF-8.
                    ->setParameter('id', new Ulid(), UlidType::NAME)
                    ->setParameter('company_id', $companyId, UlidType::NAME)
                    ->setParameter('setting_key', $key)
                    ->setParameter('description', $description)
                    ->setParameter('field_type', ImageUploadType::class);

                $this->addSql($insert->getSQL(), $insert->getParameters(), $insert->getParameterTypes());
            }
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::SETTINGS as $key => $description) {
            $this->addSql('DELETE FROM app_config WHERE setting_key = ?', [$key]);
        }
    }
}
