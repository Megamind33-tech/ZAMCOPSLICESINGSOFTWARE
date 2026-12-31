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
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\LicensingBundle\Service\StaffRoles;
use SolidWorx\Platform\PlatformBundle\Console\Command;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use function sprintf;
use function strcasecmp;

/**
 * For the only administrator who lost both phone and backup codes. Otherwise use Licensing > Staff roles.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\SecondStepTest
 */
#[AsCommand(
    name: 'zamcops:staff:reset-phone-code',
    description: 'Let somebody who lost their phone set up a new one at their next sign-in',
)]
final class ResetPhoneCodeCommand extends Command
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

        foreach ($this->entityManager->getRepository(Company::class)->findAll() as $company) {
            $found = $this->tenantManager->runAs($company, function () use ($email): bool {
                foreach ($this->staff->members() as $member) {
                    if (0 === strcasecmp((string) $member->getUser()->getEmail(), $email)) {
                        $this->staff->resetSecondStep($member->getId()->toBase58(), new Actor('system', 'System'));

                        return true;
                    }
                }

                return false;
            });

            if ($found) {
                $this->io->success(sprintf('%s signs in with the password alone now.', $email));

                return self::SUCCESS;
            }
        }

        $this->io->error(sprintf('Nobody on the staff signs in with %s.', $email));

        return self::FAILURE;
    }
}
