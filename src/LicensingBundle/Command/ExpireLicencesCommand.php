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
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\LicensingBundle\Service\LicensingWorkflow;
use SolidWorx\Platform\PlatformBundle\Console\Command;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Scheduler\Attribute\AsCronTask;
use function sprintf;

/**
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\StaffScreensTest
 */
#[AsCommand(
    name: 'zamcops:licences:expire',
    description: 'Mark licences whose last valid day has passed as expired',
)]
#[AsCronTask('#midnight', schedule: 'expire_licences')]
final class ExpireLicencesCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TenantManager $tenantManager,
        private readonly LicensingWorkflow $workflow,
    ) {
        parent::__construct();
    }

    protected function handle(): int
    {
        $expired = 0;

        foreach ($this->entityManager->getRepository(Company::class)->findAll() as $company) {
            $expired += $this->tenantManager->runAs($company, fn (): int => $this->workflow->expireDue(new Actor('system', 'System')));
        }

        $this->io->success(sprintf('Marked %d licence(s) as expired.', $expired));

        return self::SUCCESS;
    }
}
