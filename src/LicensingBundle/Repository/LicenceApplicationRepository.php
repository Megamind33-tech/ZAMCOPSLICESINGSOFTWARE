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

namespace SolidInvoice\LicensingBundle\Repository;

use Doctrine\Persistence\ManagerRegistry;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidWorx\Platform\PlatformBundle\Repository\EntityRepository;

/**
 * @extends EntityRepository<LicenceApplication>
 */
class LicenceApplicationRepository extends EntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LicenceApplication::class);
    }

    /**
     * The invoice, unless it is one of a head office that another officer looks after.
     */
    public function findVisibleInvoice(LicenceApplication $application): ?Invoice
    {
        $id = $application->getInvoice()?->getId();

        return null === $id ? null : $this->getEntityManager()->getRepository(Invoice::class)->findOneBy(['id' => $id]);
    }
}
