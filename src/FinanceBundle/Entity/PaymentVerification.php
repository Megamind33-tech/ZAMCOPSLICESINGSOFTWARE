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

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use SolidInvoice\CoreBundle\Traits\Entity\CompanyAware;
use SolidInvoice\FinanceBundle\Enum\VerificationMethod;
use SolidInvoice\FinanceBundle\Repository\PaymentVerificationRepository;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantAwareInterface;
use Symfony\Bridge\Doctrine\IdGenerator\UlidGenerator;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Uid\Ulid;

/**
 * Proof that a payment was confirmed. A receipt can only ever be issued for a verified payment,
 * and a payment can be verified once.
 */
#[ORM\Table(name: PaymentVerification::TABLE_NAME)]
#[ORM\Entity(repositoryClass: PaymentVerificationRepository::class)]
class PaymentVerification implements ImmutableRecord, TenantAwareInterface
{
    final public const string TABLE_NAME = 'finance_payment_verifications';

    use CompanyAware;

    #[ORM\Column(name: 'id', type: UlidType::NAME)]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: UlidGenerator::class)]
    private ?Ulid $id = null;

    #[ORM\OneToOne(targetEntity: Payment::class)]
    #[ORM\JoinColumn(name: 'payment_id', nullable: false, onDelete: 'RESTRICT')]
    private Payment $payment;

    #[ORM\Column(name: 'method', type: Types::STRING, length: 30, enumType: VerificationMethod::class)]
    private VerificationMethod $method;

    /** Gateway transaction id, bank statement line or evidence reference. */
    #[ORM\Column(name: 'evidence_reference', type: Types::STRING, length: 255)]
    private string $evidenceReference;

    #[ORM\Column(name: 'verified_by_id', type: Types::STRING, length: 40)]
    private string $verifiedById;

    #[ORM\Column(name: 'verified_by_label', type: Types::STRING, length: 200)]
    private string $verifiedByLabel;

    #[ORM\Column(name: 'verified_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $verifiedAt;

    public function __construct(Payment $payment, VerificationMethod $method, string $evidenceReference, string $verifiedById, string $verifiedByLabel, DateTimeImmutable $verifiedAt)
    {
        $this->payment = $payment;
        $this->method = $method;
        $this->evidenceReference = $evidenceReference;
        $this->verifiedById = $verifiedById;
        $this->verifiedByLabel = $verifiedByLabel;
        $this->verifiedAt = $verifiedAt;
    }

    public function getId(): ?Ulid
    {
        return $this->id;
    }

    public function getPayment(): Payment
    {
        return $this->payment;
    }

    public function getMethod(): VerificationMethod
    {
        return $this->method;
    }

    public function getEvidenceReference(): string
    {
        return $this->evidenceReference;
    }

    public function getVerifiedById(): string
    {
        return $this->verifiedById;
    }

    public function getVerifiedByLabel(): string
    {
        return $this->verifiedByLabel;
    }

    public function getVerifiedAt(): DateTimeImmutable
    {
        return $this->verifiedAt;
    }
}
