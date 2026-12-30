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
use Override;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\LicensingBundle\Service\StaffRoles;
use SolidWorx\Platform\PlatformBundle\Console\Command;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use function sprintf;
use function strcasecmp;

/**
 * For the owner of the installation who does not hold the role that gives out roles. Otherwise use
 * Licensing > Staff roles.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\StaffScreensTest
 */
#[AsCommand(
    name: 'zamcops:staff:make-administrator',
    description: 'Give somebody on the staff the Administrator role, which lets them edit everybody\'s roles',
)]
final class MakeAdministratorCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TenantManager $tenantManager,
        private readonly StaffRoles $staff,
    ) {
        parent::__construct();
    }

    #[Override]
    protected function configure(): void
    {
        $this->addArgument('email', InputArgument::REQUIRED, 'The email address the person signs in with');
    }

    protected function handle(): int
    {
        $email = (string) $this->io->getArgument('email');
        $found = false;

        foreach ($this->entityManager->getRepository(Company::class)->findAll() as $company) {
            $found = $this->tenantManager->runAs($company, function () use ($email): bool {
                foreach ($this->staff->members() as $member) {
                    if (0 === strcasecmp((string) $member->getUser()->getEmail(), $email)) {
                        $this->staff->assign($member->getId()->toBase58(), [...$member->getStaffRoles(), StaffRole::Administrator], new Actor('system', 'System'));

                        return true;
                    }
                }

                return false;
            }) || $found;
        }

        if (! $found) {
            $this->io->error(sprintf('Nobody on the staff signs in with %s.', $email));

            return self::FAILURE;
        }

        $this->io->success(sprintf('%s is an administrator. Open Licensing > Staff roles to edit roles.', $email));

        return self::SUCCESS;
    }
}
