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

namespace SolidInvoice\FinanceBundle\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use SolidInvoice\FinanceBundle\Entity\ImmutableRecord;
use SolidInvoice\FinanceBundle\Entity\PaymentAllocation;
use SolidInvoice\FinanceBundle\Exception\FinanceException;
use SolidInvoice\FinanceBundle\Exception\ImmutableRecordException;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use function in_array;

/**
 * Two guarantees, enforced for every flush:
 *  - finance records are insert-only;
 *  - a confirmed payment, or an invoice that has taken money, is never deleted.
 * PostgreSQL triggers (see the migration) back this up against writes that bypass the ORM.
 */
#[AsDoctrineListener(Events::onFlush)]
final class ImmutableRecordSubscriber
{
    /** Payments in these states are financial records and are never deleted. */
    public const array CONFIRMED = [PaymentStatus::Captured, PaymentStatus::Refunded, PaymentStatus::Credit, PaymentStatus::Cancelled];

    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $unitOfWork = $em->getUnitOfWork();

        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            if ($entity instanceof ImmutableRecord) {
                throw ImmutableRecordException::for($entity::class, 'changed');
            }
        }

        foreach ($unitOfWork->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof ImmutableRecord) {
                throw ImmutableRecordException::for($entity::class, 'deleted');
            }

            if ($entity instanceof Payment && in_array($entity->getStatus(), self::CONFIRMED, true)) {
                throw FinanceException::because('A confirmed payment cannot be deleted. Reverse it instead.');
            }

            if ($entity instanceof Invoice && $this->hasTakenMoney($entity, $em)) {
                throw FinanceException::because('An invoice that has received payments cannot be deleted. Cancel it or reverse the payments instead.');
            }
        }
    }

    private function hasTakenMoney(Invoice $invoice, \Doctrine\ORM\EntityManagerInterface $em): bool
    {
        $allocations = (int) $em->createQuery('SELECT COUNT(a.id) FROM ' . PaymentAllocation::class . ' a WHERE a.invoice = :i')
            ->setParameter('i', $invoice->getId(), \Symfony\Bridge\Doctrine\Types\UlidType::NAME)
            ->getSingleScalarResult();

        if ($allocations > 0) {
            return true;
        }

        foreach ($invoice->getPayments() as $payment) {
            if (in_array($payment->getStatus(), self::CONFIRMED, true)) {
                return true;
            }
        }

        return false;
    }
}
