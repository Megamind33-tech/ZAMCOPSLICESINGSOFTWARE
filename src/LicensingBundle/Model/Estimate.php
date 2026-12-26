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

namespace SolidInvoice\LicensingBundle\Model;

use DateTimeImmutable;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Tariff\FeeCalculation;
use Symfony\Component\Uid\Ulid;

/**
 * What the licence of an application would cost, before it is invoiced. It is not stored: it is worked out from the
 * tariff each time, so it has the id of the application.
 */
final readonly class Estimate
{
    public function __construct(
        public LicenceApplication $application,
        public FeeCalculation $fee,
        public DateTimeImmutable $date,
    ) {
    }

    public function getClient(): Client
    {
        return $this->application->getClient();
    }

    public function getId(): ?Ulid
    {
        return $this->application->getId();
    }

    public function getCompany(): Company
    {
        return $this->application->getCompany();
    }
}
