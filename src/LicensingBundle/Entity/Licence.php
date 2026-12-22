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
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\CoreBundle\Traits\Entity\CompanyAware;
use SolidInvoice\LicensingBundle\Enum\LicenceStatus;
use SolidInvoice\LicensingBundle\Exception\LicensingException;
use SolidInvoice\LicensingBundle\Repository\LicenceRepository;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantAwareInterface;
use Symfony\Bridge\Doctrine\IdGenerator\UlidGenerator;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Uid\Ulid;

#[ORM\Table(name: Licence::TABLE_NAME)]
#[ORM\Entity(repositoryClass: LicenceRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_licence_number', columns: ['company_id', 'number'])]
#[ORM\UniqueConstraint(name: 'uniq_licence_verification_code', columns: ['verification_code'])]
class Licence implements TenantAwareInterface
{
    final public const string TABLE_NAME = 'licensing_licences';

    use CompanyAware;

    #[ORM\Column(name: 'id', type: UlidType::NAME)]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: UlidGenerator::class)]
    private ?Ulid $id = null;

    #[ORM\Column(name: 'number', type: Types::STRING, length: 40)]
    private string $number;

    #[ORM\Column(name: 'verification_code', type: Types::STRING, length: 32)]
    private string $verificationCode;

    #[ORM\OneToOne(targetEntity: LicenceApplication::class)]
    #[ORM\JoinColumn(name: 'application_id', nullable: false, onDelete: 'RESTRICT')]
    private LicenceApplication $application;

    #[ORM\ManyToOne(targetEntity: Client::class)]
    #[ORM\JoinColumn(name: 'client_id', nullable: false, onDelete: 'RESTRICT')]
    private Client $client;

    #[ORM\ManyToOne(targetEntity: LicenceType::class)]
    #[ORM\JoinColumn(name: 'licence_type_id', nullable: false, onDelete: 'RESTRICT')]
    private LicenceType $licenceType;

    #[ORM\Column(name: 'units', type: Types::INTEGER)]
    private int $units;

    #[ORM\Column(name: 'status', type: Types::STRING, length: 20, enumType: LicenceStatus::class)]
    private LicenceStatus $status = LicenceStatus::Active;

    #[ORM\Column(name: 'valid_from', type: Types::DATE_IMMUTABLE)]
    private DateTimeImmutable $validFrom;

    #[ORM\Column(name: 'valid_until', type: Types::DATE_IMMUTABLE)]
    private DateTimeImmutable $validUntil;

    #[ORM\Column(name: 'issued_by_id', type: Types::STRING, length: 40)]
    private string $issuedById;

    #[ORM\Column(name: 'issued_by_label', type: Types::STRING, length: 200)]
    private string $issuedByLabel;

    #[ORM\Column(name: 'issued_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $issuedAt;

    public function __construct(string $number, string $verificationCode, LicenceApplication $application, int $units, DateTimeImmutable $validFrom, DateTimeImmutable $validUntil, string $issuedById, string $issuedByLabel, DateTimeImmutable $issuedAt)
    {
        $this->number = $number;
        $this->verificationCode = $verificationCode;
        $this->application = $application;
        $this->client = $application->getClient();
        $this->licenceType = $application->getLicenceType();
        $this->units = $units;
        $this->validFrom = $validFrom;
        $this->validUntil = $validUntil;
        $this->issuedById = $issuedById;
        $this->issuedByLabel = $issuedByLabel;
        $this->issuedAt = $issuedAt;
    }

    public function getId(): ?Ulid
    {
        return $this->id;
    }

    public function getNumber(): string
    {
        return $this->number;
    }

    public function getVerificationCode(): string
    {
        return $this->verificationCode;
    }

    public function getApplication(): LicenceApplication
    {
        return $this->application;
    }

    public function getClient(): Client
    {
        return $this->client;
    }

    public function getLicenceType(): LicenceType
    {
        return $this->licenceType;
    }

    public function getUnits(): int
    {
        return $this->units;
    }

    public function getStatus(): LicenceStatus
    {
        return $this->status;
    }

    public function getValidFrom(): DateTimeImmutable
    {
        return $this->validFrom;
    }

    public function getValidUntil(): DateTimeImmutable
    {
        return $this->validUntil;
    }

    public function getIssuedByLabel(): string
    {
        return $this->issuedByLabel;
    }

    public function getIssuedAt(): DateTimeImmutable
    {
        return $this->issuedAt;
    }

    public function isValidOn(DateTimeImmutable $date): bool
    {
        // Renewing early does not cut short the period already paid for.
        return \in_array($this->status, [LicenceStatus::Active, LicenceStatus::Renewed], true)
            && $date >= $this->validFrom
            && $date <= $this->validUntil;
    }

    public function markStatus(LicenceStatus $status): void
    {
        if (LicenceStatus::Revoked === $this->status) {
            throw LicensingException::because('A revoked licence cannot change status.');
        }

        $this->status = $status;
    }
}
