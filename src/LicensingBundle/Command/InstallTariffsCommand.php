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

namespace SolidInvoice\LicensingBundle\Command;

use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\LicensingBundle\Service\TariffInstaller;
use SolidWorx\Platform\PlatformBundle\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use function sprintf;

#[AsCommand(
    name: 'zamcops:tariffs:install',
    description: 'Add the ZAMCOPS tariffs that are missing, leaving the existing ones as they are',
)]
final class InstallTariffsCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TariffInstaller $installer,
    ) {
        parent::__construct();
    }

    protected function handle(): int
    {
        $added = 0;

        foreach ($this->entityManager->getRepository(Company::class)->findAll() as $office) {
            $added += $this->installer->install($office);
        }

        $this->io->success(sprintf('Added %d tariff(s).', $added));

        return self::SUCCESS;
    }
}
