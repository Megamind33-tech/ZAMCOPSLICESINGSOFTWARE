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

namespace SolidInvoice\FinanceBundle\Entity;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use SolidInvoice\CoreBundle\Traits\Entity\CompanyAware;
use SolidInvoice\FinanceBundle\Repository\AuditEventRepository;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantAwareInterface;
use Symfony\Bridge\Doctrine\IdGenerator\UlidGenerator;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Uid\Ulid;
use function hash;
use function implode;
use function json_encode;
use function ksort;

/**
 * One link in a per-company hash chain. Each event commits to the one before it, so removing
 * or editing history breaks verification.
 */
#[ORM\Table(name: AuditEvent::TABLE_NAME)]
#[ORM\Entity(repositoryClass: AuditEventRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_finance_audit_seq', columns: ['company_id', 'sequence'])]
#[ORM\Index(name: 'idx_finance_audit_subject', columns: ['subject_type', 'subject_id'])]
class AuditEvent implements ImmutableRecord, TenantAwareInterface
{
    final public const string TABLE_NAME = 'finance_audit_events';

    final public const string GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    use CompanyAware;

    #[ORM\Column(name: 'id', type: UlidType::NAME)]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: UlidGenerator::class)]
    private ?Ulid $id = null;

    #[ORM\Column(name: 'sequence', type: Types::BIGINT)]
    private int $sequence;

    #[ORM\Column(name: 'action', type: Types::STRING, length: 80)]
    private string $action;

    #[ORM\Column(name: 'subject_type', type: Types::STRING, length: 80)]
    private string $subjectType;

    #[ORM\Column(name: 'subject_id', type: Types::STRING, length: 40)]
    private string $subjectId;

    #[ORM\Column(name: 'actor_id', type: Types::STRING, length: 40)]
    private string $actorId;

    #[ORM\Column(name: 'actor_label', type: Types::STRING, length: 200)]
    private string $actorLabel;

    /** @var array<string, scalar|null> */
    #[ORM\Column(name: 'payload', type: Types::JSON)]
    private array $payload;

    #[ORM\Column(name: 'previous_hash', type: Types::STRING, length: 64)]
    private string $previousHash;

    #[ORM\Column(name: 'hash', type: Types::STRING, length: 64)]
    private string $hash;

    #[ORM\Column(name: 'occurred_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $occurredAt;

    /**
     * @param array<string, scalar|null> $payload
     */
    public function __construct(
        int $sequence,
        string $action,
        string $subjectType,
        string $subjectId,
        string $actorId,
        string $actorLabel,
        array $payload,
        string $previousHash,
        DateTimeImmutable $occurredAt,
    ) {
        ksort($payload);

        $this->sequence = $sequence;
        $this->action = $action;
        $this->subjectType = $subjectType;
        $this->subjectId = $subjectId;
        $this->actorId = $actorId;
        $this->actorLabel = $actorLabel;
        $this->payload = $payload;
        $this->previousHash = $previousHash;
        $this->occurredAt = self::truncate($occurredAt);
        $this->hash = self::computeHash($previousHash, $sequence, $action, $subjectType, $subjectId, $actorId, $payload, $this->occurredAt);
    }

    /**
     * Whole seconds in UTC: what survives a round trip through any supported database.
     */
    public static function truncate(DateTimeImmutable $at): DateTimeImmutable
    {
        return (new DateTimeImmutable('@' . $at->getTimestamp()))->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * @param array<string, scalar|null> $payload
     */
    public static function computeHash(string $previousHash, int $sequence, string $action, string $subjectType, string $subjectId, string $actorId, array $payload, DateTimeImmutable $occurredAt): string
    {
        ksort($payload);

        return hash('sha256', implode('|', [
            $previousHash,
            $sequence,
            $action,
            $subjectType,
            $subjectId,
            $actorId,
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            self::truncate($occurredAt)->format('Y-m-d\TH:i:s\Z'),
        ]));
    }

    public function verifies(string $expectedPreviousHash): bool
    {
        return $this->previousHash === $expectedPreviousHash
            && $this->hash === self::computeHash($this->previousHash, $this->sequence, $this->action, $this->subjectType, $this->subjectId, $this->actorId, $this->payload, $this->occurredAt);
    }

    public function getId(): ?Ulid
    {
        return $this->id;
    }

    public function getSequence(): int
    {
        return $this->sequence;
    }

    public function getAction(): string
    {
        return $this->action;
    }

    public function getSubjectType(): string
    {
        return $this->subjectType;
    }

    public function getSubjectId(): string
    {
        return $this->subjectId;
    }

    public function getActorId(): string
    {
        return $this->actorId;
    }

    public function getActorLabel(): string
    {
        return $this->actorLabel;
    }

    /** @return array<string, scalar|null> */
    public function getPayload(): array
    {
        return $this->payload;
    }

    public function getOccurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }

    public function getPreviousHash(): string
    {
        return $this->previousHash;
    }

    public function getHash(): string
    {
        return $this->hash;
    }
}
