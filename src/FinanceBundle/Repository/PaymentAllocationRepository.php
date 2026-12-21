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

use Brick\Math\BigInteger;
use Doctrine\Persistence\ManagerRegistry;
use SolidInvoice\FinanceBundle\Entity\PaymentAllocation;
use SolidInvoice\FinanceBundle\Entity\Reversal;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidWorx\Platform\PlatformBundle\Repository\EntityRepository;
use Symfony\Bridge\Doctrine\Types\UlidType;

/**
 * @extends EntityRepository<PaymentAllocation>
 */
class PaymentAllocationRepository extends EntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PaymentAllocation::class);
    }

    /** Gross amount allocated from a payment, reversals ignored. */
    public function grossAllocatedForPayment(Payment $payment): BigInteger
    {
        return $this->sum('SELECT SUM(a.amount) FROM ' . PaymentAllocation::class . ' a WHERE a.payment = :p', ['p' => $payment->getId()]);
    }

    /** Amount allocated to an invoice, after the reversals recorded against those allocations. */
    public function netAllocatedForInvoice(Invoice $invoice): BigInteger
    {
        $allocated = $this->sum('SELECT SUM(a.amount) FROM ' . PaymentAllocation::class . ' a WHERE a.invoice = :i', ['i' => $invoice->getId()]);
        $reversed = $this->sum('SELECT SUM(r.amount) FROM ' . Reversal::class . ' r JOIN r.allocation a WHERE a.invoice = :i', ['i' => $invoice->getId()]);

        return $allocated->minus($reversed);
    }

    public function findByIdempotencyKey(string $key): ?PaymentAllocation
    {
        return $this->findOneBy(['idempotencyKey' => $key]);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function sum(string $dql, array $params): BigInteger
    {
        $query = $this->getEntityManager()->createQuery($dql);

        foreach ($params as $name => $value) {
            $query->setParameter($name, $value, UlidType::NAME);
        }

        $result = $query->getSingleScalarResult();

        return BigInteger::of($result ?? 0);
    }
}
