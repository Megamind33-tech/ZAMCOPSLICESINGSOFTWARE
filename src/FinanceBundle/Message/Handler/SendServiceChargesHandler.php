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

namespace SolidInvoice\FinanceBundle\Message\Handler;

use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\FinanceBundle\Lenco\ServiceCharges;
use SolidInvoice\FinanceBundle\Message\SendServiceCharges;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantManager;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @see \SolidInvoice\FinanceBundle\Tests\Functional\ServiceChargeTest
 */
#[AsMessageHandler]
final readonly class SendServiceChargesHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TenantManager $tenantManager,
        private ServiceCharges $serviceCharges,
    ) {
    }

    public function __invoke(SendServiceCharges $message): void
    {
        $company = $this->entityManager->getRepository(Company::class)->find($message->companyId);

        if ($company instanceof Company) {
            $this->tenantManager->runAs($company, $this->serviceCharges->sendDue(...));
        }
    }
}
