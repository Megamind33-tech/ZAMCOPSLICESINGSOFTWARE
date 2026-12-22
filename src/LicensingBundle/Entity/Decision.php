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

namespace SolidInvoice\LicensingBundle\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use SolidInvoice\CoreBundle\Traits\Entity\CompanyAware;
use SolidInvoice\FinanceBundle\Entity\ImmutableRecord;
use SolidInvoice\LicensingBundle\Repository\DecisionRepository;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantAwareInterface;
use Symfony\Bridge\Doctrine\IdGenerator\UlidGenerator;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Uid\Ulid;

/**
 * The approval (or refusal) of an application. Recorded independently of any payment.
 */
#[ORM\Table(name: Decision::TABLE_NAME)]
#[ORM\Entity(repositoryClass: DecisionRepository::class)]
class Decision implements ImmutableRecord, TenantAwareInterface
{
    final public const string TABLE_NAME = 'licensing_decisions';

    use CompanyAware;

    #[ORM\Column(name: 'id', type: UlidType::NAME)]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: UlidGenerator::class)]
    private ?Ulid $id = null;

    #[ORM\OneToOne(targetEntity: LicenceApplication::class)]
    #[ORM\JoinColumn(name: 'application_id', nullable: false, onDelete: 'RESTRICT')]
    private LicenceApplication $application;

    #[ORM\Column(name: 'approved', type: Types::BOOLEAN)]
    private bool $approved;

    #[ORM\Column(name: 'reason', type: Types::TEXT)]
    private string $reason;

    #[ORM\Column(name: 'decided_by_id', type: Types::STRING, length: 40)]
    private string $decidedById;

    #[ORM\Column(name: 'decided_by_label', type: Types::STRING, length: 200)]
    private string $decidedByLabel;

    #[ORM\Column(name: 'decided_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $decidedAt;

    public function __construct(LicenceApplication $application, bool $approved, string $reason, string $decidedById, string $decidedByLabel, DateTimeImmutable $decidedAt)
    {
        $this->application = $application;
        $this->approved = $approved;
        $this->reason = $reason;
        $this->decidedById = $decidedById;
        $this->decidedByLabel = $decidedByLabel;
        $this->decidedAt = $decidedAt;
    }

    public function isApproved(): bool
    {
        return $this->approved;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    public function getDecidedByLabel(): string
    {
        return $this->decidedByLabel;
    }

    public function getDecidedAt(): DateTimeImmutable
    {
        return $this->decidedAt;
    }

    public function getDecidedById(): string
    {
        return $this->decidedById;
    }
}
