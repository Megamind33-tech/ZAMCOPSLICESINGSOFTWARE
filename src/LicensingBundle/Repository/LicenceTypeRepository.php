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
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidWorx\Platform\PlatformBundle\Repository\EntityRepository;

/**
 * @extends EntityRepository<LicenceType>
 */
class LicenceTypeRepository extends EntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LicenceType::class);
    }

    /**
     * The index all tariffs share, or null as long as there are none.
     */
    public function getPriceIndex(): ?int
    {
        return $this->findOneBy([])?->getPriceIndex();
    }
}
