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

namespace SolidInvoice\LicensingBundle\Message\Handler;

use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Exception\LicensingException;
use SolidInvoice\LicensingBundle\Message\IssueLicence;
use SolidInvoice\LicensingBundle\Service\LicensingWorkflow;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantManager;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\AutomaticLicenceTest
 */
#[AsMessageHandler]
final readonly class IssueLicenceHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TenantManager $tenantManager,
        private LicensingWorkflow $workflow,
    ) {
    }

    public function __invoke(IssueLicence $message): void
    {
        $company = $this->entityManager->getRepository(Company::class)->find($message->companyId);

        if (! $company instanceof Company) {
            return;
        }

        $this->tenantManager->runAs($company, function () use ($message): void {
            $application = $this->entityManager->getRepository(LicenceApplication::class)->find($message->applicationId);

            if (! $application instanceof LicenceApplication) {
                return;
            }

            try {
                $this->workflow->issueWhenReady($application);
            } catch (LicensingException $e) {
                // Trying again changes nothing. It waits for staff, who are told the reason when they issue it.
                throw new UnrecoverableMessageHandlingException($e->getMessage(), 0, $e);
            }
        });
    }
}
