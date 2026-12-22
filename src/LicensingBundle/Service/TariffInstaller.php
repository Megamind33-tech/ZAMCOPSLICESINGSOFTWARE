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

namespace SolidInvoice\LicensingBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidInvoice\LicensingBundle\Tariff\Tariff;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantManager;

/**
 * Adds the ZAMCOPS tariffs an office does not have yet. Never touches the ones it has.
 */
final readonly class TariffInstaller
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TenantManager $tenantManager,
    ) {
    }

    /**
     * @return int how many were added
     */
    public function install(Company $office): int
    {
        return $this->tenantManager->runAs($office, function () use ($office): int {
            $added = 0;
            $types = $this->entityManager->getRepository(LicenceType::class);
            $index = $types->findOneBy([])?->getPriceIndex();
            // Entering a company empties the entity manager, so the one that was passed in is no longer known to it.
            $managed = $this->entityManager->getReference(Company::class, $office->getId());

            foreach (Tariff::cases() as $tariff) {
                if ($types->findOneBy(['code' => $tariff->value]) instanceof LicenceType) {
                    continue;
                }

                // The rates are in kwacha.
                $type = LicenceType::forTariff($tariff, 'ZMW');
                $type->setCompany($managed);
                $type->setPriceIndex($index ?? $type->getPriceIndex());
                $this->entityManager->persist($type);
                ++$added;
            }

            $this->entityManager->flush();

            return $added;
        });
    }
}
