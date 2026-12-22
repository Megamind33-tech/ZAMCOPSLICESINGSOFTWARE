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
use SolidInvoice\LicensingBundle\Repository\LicenceTypeRepository;
use function json_encode;

/**
 * Saves a tariff together with a record of who set it.
 */
final readonly class LicenceTypeEditor
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private FinanceTransaction $transaction,
        private AuditTrail $audit,
        private LicenceTypeRepository $types,
    ) {
    }

    /**
     * Raises or lowers every tariff at once, for instance to follow the consumer price index.
     */
    public function setPriceIndex(int $index, Actor $by): void
    {
        $this->transaction->run(function () use ($index, $by): void {
            foreach ($this->entityManager->getRepository(LicenceType::class)->findAll() as $type) {
                $type->setPriceIndex($index);
            }

            $this->entityManager->flush();
            $this->audit->record('tariffs.price_index', 'LicenceType', 'all', $by, ['price_index' => $index]);
        });
    }

    public function save(LicenceType $type, Actor $by): void
    {
        $this->transaction->run(function () use ($type, $by): void {
            $action = 'licence_type.updated';

            if (! $this->entityManager->contains($type)) {
                $action = 'licence_type.created';
                $type->setPriceIndex($this->types->getPriceIndex() ?? $type->getPriceIndex());
            }

            $this->entityManager->persist($type);
            $this->entityManager->flush();
            $this->audit->record($action, 'LicenceType', $type->getCode(), $by, [
                'name' => $type->getName(),
                'currency' => $type->getCurrency(),
                'base_fee' => (string) $type->getBaseFee(),
                'unit_fee' => (string) $type->getUnitFee(),
                'rates' => json_encode($type->getRates(), JSON_THROW_ON_ERROR),
                'price_index' => $type->getPriceIndex(),
                'validity_months' => $type->getValidityMonths(),
                'payment_first' => $type->isPaymentRequiredBeforeIssue(),
                'active' => $type->isActive(),
            ]);
        });
    }
}
