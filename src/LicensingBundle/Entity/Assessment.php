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

use Brick\Math\BigInteger;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use SolidInvoice\CoreBundle\Doctrine\Type\BigIntegerType;
use SolidInvoice\CoreBundle\Traits\Entity\CompanyAware;
use SolidInvoice\FinanceBundle\Entity\ImmutableRecord;
use SolidInvoice\LicensingBundle\Repository\AssessmentRepository;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantAwareInterface;
use Symfony\Bridge\Doctrine\IdGenerator\UlidGenerator;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Uid\Ulid;

/**
 * The assessor's finding, with the fee quoted at that moment. Insert-only: a new assessment
 * supersedes nothing, it is the record of what was decided on.
 */
#[ORM\Table(name: Assessment::TABLE_NAME)]
#[ORM\Entity(repositoryClass: AssessmentRepository::class)]
class Assessment implements ImmutableRecord, TenantAwareInterface
{
    final public const string TABLE_NAME = 'licensing_assessments';

    use CompanyAware;

    #[ORM\Column(name: 'id', type: UlidType::NAME)]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: UlidGenerator::class)]
    private ?Ulid $id = null;

    #[ORM\OneToOne(targetEntity: LicenceApplication::class)]
    #[ORM\JoinColumn(name: 'application_id', nullable: false, onDelete: 'RESTRICT')]
    private LicenceApplication $application;

    #[ORM\Column(name: 'assessor_id', type: Types::STRING, length: 40)]
    private string $assessorId;

    #[ORM\Column(name: 'assessor_label', type: Types::STRING, length: 200)]
    private string $assessorLabel;

    #[ORM\Column(name: 'verified_units', type: Types::INTEGER)]
    private int $verifiedUnits;

    #[ORM\Column(name: 'recommended', type: Types::BOOLEAN)]
    private bool $recommended;

    #[ORM\Column(name: 'notes', type: Types::TEXT)]
    private string $notes;

    #[ORM\Column(name: 'base_fee', type: BigIntegerType::NAME)]
    private BigInteger $baseFee;

    #[ORM\Column(name: 'unit_fee', type: BigIntegerType::NAME)]
    private BigInteger $unitFee;

    #[ORM\Column(name: 'total_fee', type: BigIntegerType::NAME)]
    private BigInteger $totalFee;

    #[ORM\Column(name: 'currency', type: Types::STRING, length: 3)]
    private string $currency;

    #[ORM\Column(name: 'assessed_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $assessedAt;

    /**
     * What the assessor confirmed, for a type with a tariff.
     *
     * @var array<string, bool|int|string>|null
     */
    #[ORM\Column(name: 'answers', type: Types::JSON, nullable: true)]
    private ?array $answers;

    /**
     * How the fee was reached, line by line. The amounts are in minor units and add up to the total.
     *
     * @var list<array{label: string, detail: string, amount: string}>|null
     */
    #[ORM\Column(name: 'breakdown', type: Types::JSON, nullable: true)]
    private ?array $breakdown;

    /**
     * @param array<string, bool|int|string>|null                             $answers
     * @param list<array{label: string, detail: string, amount: string}>|null $breakdown
     */
    public function __construct(LicenceApplication $application, string $assessorId, string $assessorLabel, int $verifiedUnits, bool $recommended, string $notes, BigInteger $baseFee, BigInteger $unitFee, BigInteger $totalFee, string $currency, DateTimeImmutable $assessedAt, ?array $answers = null, ?array $breakdown = null)
    {
        $this->application = $application;
        $this->assessorId = $assessorId;
        $this->assessorLabel = $assessorLabel;
        $this->verifiedUnits = $verifiedUnits;
        $this->recommended = $recommended;
        $this->notes = $notes;
        $this->baseFee = $baseFee;
        $this->unitFee = $unitFee;
        $this->totalFee = $totalFee;
        $this->currency = $currency;
        $this->assessedAt = $assessedAt;
        $this->answers = $answers;
        $this->breakdown = $breakdown;
    }

    public function getApplication(): LicenceApplication
    {
        return $this->application;
    }

    public function getAssessorId(): string
    {
        return $this->assessorId;
    }

    public function getAssessorLabel(): string
    {
        return $this->assessorLabel;
    }

    /**
     * @return array<string, bool|int|string>
     */
    public function getAnswers(): array
    {
        return $this->answers ?? [];
    }

    /**
     * @return list<array{label: string, detail: string, amount: string}>
     */
    public function getBreakdown(): array
    {
        return $this->breakdown ?? [];
    }

    public function getNotes(): string
    {
        return $this->notes;
    }

    public function getAssessedAt(): DateTimeImmutable
    {
        return $this->assessedAt;
    }

    public function getVerifiedUnits(): int
    {
        return $this->verifiedUnits;
    }

    public function isRecommended(): bool
    {
        return $this->recommended;
    }

    public function getBaseFee(): BigInteger
    {
        return $this->baseFee;
    }

    public function getUnitFee(): BigInteger
    {
        return $this->unitFee;
    }

    public function getTotalFee(): BigInteger
    {
        return $this->totalFee;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }
}
