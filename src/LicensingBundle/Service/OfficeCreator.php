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

use Doctrine\Persistence\ManagerRegistry;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\CoreBundle\SolidInvoiceCoreBundle;
use SolidInvoice\UserBundle\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * This system is for one office: the ZAMCOPS licensing department. The installation creates it for the
 * first user, so nobody is asked to set up a company.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\SingleOfficeTest
 */
final readonly class OfficeCreator
{
    public function __construct(
        private ManagerRegistry $registry,
        private TariffInstaller $tariffs,
        #[Autowire(env: 'bool:SOLIDINVOICE_SINGLE_OFFICE')]
        private bool $singleOffice,
    ) {
    }

    /**
     * The user must have been saved. Does nothing when there already is an office.
     *
     * @return bool whether the office was made
     */
    public function createFor(User $user): bool
    {
        if (! $this->singleOffice) {
            return false;
        }

        $em = $this->registry->getManager();

        if ($em->getRepository(Company::class)->findOneBy([]) instanceof Company) {
            return false;
        }

        $office = new Company();
        $office->setName(SolidInvoiceCoreBundle::APP_NAME);
        $office->setCountry('ZM');
        $office->currency = 'ZMW';
        $office->setOwner($user);

        // The first member becomes the administrator
        $user->addCompany($office);

        $em->persist($office);
        $em->persist($user);
        $em->flush();

        $this->tariffs->install($office);

        return true;
    }
}
