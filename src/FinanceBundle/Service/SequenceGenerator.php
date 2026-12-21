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

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use SolidInvoice\FinanceBundle\Entity\FinanceSequence;

/**
 * Hands out gapless sequence numbers. The counter row is locked until the surrounding
 * transaction ends, so two requests can never receive the same number, and a rolled back
 * transaction does not burn one.
 */
final readonly class SequenceGenerator
{
    public const string RECEIPT = 'receipt';

    public const string REVERSAL = 'reversal';

    public const string AUDIT = 'audit';

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function next(string $name): int
    {
        if (! $this->entityManager->getConnection()->isTransactionActive()) {
            throw new LogicException('A sequence number must be taken inside the transaction that uses it.');
        }

        $sequence = $this->entityManager->getRepository(FinanceSequence::class)->findOneBy(['name' => $name]);

        if (! $sequence instanceof FinanceSequence) {
            $sequence = new FinanceSequence($name);
            $this->entityManager->persist($sequence);
            $this->entityManager->flush();
        }

        $this->entityManager->lock($sequence, LockMode::PESSIMISTIC_WRITE);
        $this->entityManager->refresh($sequence, LockMode::PESSIMISTIC_WRITE);

        $value = $sequence->advance();
        $this->entityManager->flush();

        return $value;
    }
}
