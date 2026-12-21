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
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidWorx\Platform\PlatformBundle\Repository\EntityRepository;
use Symfony\Bridge\Doctrine\Types\UlidType;

/**
 * @extends EntityRepository<Reversal>
 */
class ReversalRepository extends EntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Reversal::class);
    }

    public function totalForPayment(Payment $payment): BigInteger
    {
        return $this->sum('SELECT SUM(r.amount) FROM ' . Reversal::class . ' r WHERE r.payment = :v', $payment->getId());
    }

    /** Reversals of the unallocated part of the payment (no allocation attached). */
    public function totalUnallocatedForPayment(Payment $payment): BigInteger
    {
        return $this->sum('SELECT SUM(r.amount) FROM ' . Reversal::class . ' r WHERE r.payment = :v AND r.allocation IS NULL', $payment->getId());
    }

    public function totalForAllocation(PaymentAllocation $allocation): BigInteger
    {
        return $this->sum('SELECT SUM(r.amount) FROM ' . Reversal::class . ' r WHERE r.allocation = :v', $allocation->getId());
    }

    public function findByIdempotencyKey(string $key): ?Reversal
    {
        return $this->findOneBy(['idempotencyKey' => $key]);
    }

    private function sum(string $dql, mixed $id): BigInteger
    {
        $result = $this->getEntityManager()->createQuery($dql)->setParameter('v', $id, UlidType::NAME)->getSingleScalarResult();

        return BigInteger::of($result ?? 0);
    }
}
