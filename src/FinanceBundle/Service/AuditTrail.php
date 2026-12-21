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

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SolidInvoice\FinanceBundle\Entity\AuditEvent;

/**
 * Append-only financial history. Every state change in this bundle writes one event, in the
 * same transaction as the change itself, so the two cannot disagree.
 */
final readonly class AuditTrail
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private SequenceGenerator $sequences,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param array<string, scalar|null> $payload
     */
    public function record(string $action, string $subjectType, string $subjectId, Actor $actor, array $payload = []): AuditEvent
    {
        // Taking the sequence locks its row, which also serialises writers of the hash chain.
        $sequence = $this->sequences->next(SequenceGenerator::AUDIT);

        $previous = $this->entityManager->getRepository(AuditEvent::class)->findOneBy(['sequence' => $sequence - 1]);

        $event = new AuditEvent(
            $sequence,
            $action,
            $subjectType,
            $subjectId,
            $actor->id,
            $actor->label,
            $payload,
            $previous instanceof AuditEvent ? $previous->getHash() : AuditEvent::GENESIS,
            DateTimeImmutable::createFromInterface($this->clock->now()),
        );

        $this->entityManager->persist($event);
        $this->entityManager->flush();

        return $event;
    }

    /**
     * Walks the whole chain. False means history was altered, removed or reordered.
     */
    public function verifyChain(): bool
    {
        $expectedPrevious = AuditEvent::GENESIS;
        $expectedSequence = 1;

        /** @var iterable<AuditEvent> $events */
        $events = $this->entityManager->getRepository(AuditEvent::class)->findBy([], ['sequence' => 'ASC']);

        foreach ($events as $event) {
            if ($event->getSequence() !== $expectedSequence || ! $event->verifies($expectedPrevious)) {
                return false;
            }

            $expectedPrevious = $event->getHash();
            ++$expectedSequence;
        }

        return true;
    }
}
