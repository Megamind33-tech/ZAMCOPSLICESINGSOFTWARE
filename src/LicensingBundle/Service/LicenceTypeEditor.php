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
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\FinanceBundle\Service\AuditTrail;
use SolidInvoice\FinanceBundle\Service\FinanceTransaction;
use SolidInvoice\LicensingBundle\Entity\LicenceType;

/**
 * Saves a tariff together with a record of who set it.
 */
final readonly class LicenceTypeEditor
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private FinanceTransaction $transaction,
        private AuditTrail $audit,
    ) {
    }

    public function save(LicenceType $type, Actor $by): void
    {
        $this->transaction->run(function () use ($type, $by): void {
            $action = $this->entityManager->contains($type) ? 'licence_type.updated' : 'licence_type.created';
            $this->entityManager->persist($type);
            $this->entityManager->flush();
            $this->audit->record($action, 'LicenceType', $type->getCode(), $by, [
                'name' => $type->getName(),
                'currency' => $type->getCurrency(),
                'base_fee' => (string) $type->getBaseFee(),
                'unit_fee' => (string) $type->getUnitFee(),
                'validity_months' => $type->getValidityMonths(),
                'payment_first' => $type->isPaymentRequiredBeforeIssue(),
                'active' => $type->isActive(),
            ]);
        });
    }
}
