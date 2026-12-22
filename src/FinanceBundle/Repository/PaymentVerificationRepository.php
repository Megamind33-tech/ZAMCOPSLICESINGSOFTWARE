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

namespace SolidInvoice\FinanceBundle\Repository;

use Doctrine\Persistence\ManagerRegistry;
use SolidInvoice\FinanceBundle\Entity\PaymentVerification;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidWorx\Platform\PlatformBundle\Repository\EntityRepository;
use Symfony\Bridge\Doctrine\Types\UlidType;
use function sprintf;

/**
 * @extends EntityRepository<PaymentVerification>
 */
class PaymentVerificationRepository extends EntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PaymentVerification::class);
    }

    /**
     * Payments received against an invoice that nobody has confirmed against evidence yet.
     *
     * @return list<Payment>
     */
    public function findUnconfirmedPayments(Invoice $invoice): array
    {
        /** @var list<Payment> $payments */
        $payments = $this->getEntityManager()->createQueryBuilder()
            ->select('p')
            ->from(Payment::class, 'p')
            ->where('p.invoice = :invoice')
            ->andWhere('p.status = :status')
            ->andWhere(sprintf('NOT EXISTS (SELECT v.id FROM %s v WHERE v.payment = p)', PaymentVerification::class))
            ->setParameter('invoice', $invoice->getId(), UlidType::NAME)
            ->setParameter('status', PaymentStatus::Captured->value)
            ->orderBy('p.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $payments;
    }
}
