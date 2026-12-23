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

namespace SolidInvoice\FinanceBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\CoreBundle\Doctrine\Filter\OwnClientsFilter;
use Throwable;

/**
 * Runs a financial operation atomically. Unlike EntityManager::wrapInTransaction, a failed
 * operation (typically a rejected business rule) rolls back but leaves the EntityManager usable,
 * so one bad request in a batch does not take down the rest.
 *
 * It works on complete records, also for an officer who only sees their own clients: a balance is never worked out
 * from a part of them. What somebody may start is checked before.
 */
final readonly class FinanceTransaction
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    public function run(callable $operation): mixed
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $result = OwnClientsFilter::without($this->entityManager, $operation);
            $connection->commit();

            return $result;
        } catch (Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }
    }
}
