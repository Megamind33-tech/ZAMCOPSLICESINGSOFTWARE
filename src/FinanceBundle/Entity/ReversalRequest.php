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

use Brick\Math\BigInteger;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use SolidInvoice\CoreBundle\Doctrine\Type\BigIntegerType;
use SolidInvoice\CoreBundle\Traits\Entity\CompanyAware;
use SolidInvoice\FinanceBundle\Enum\ReversalRequestStatus;
use SolidInvoice\FinanceBundle\Exception\FinanceException;
use SolidInvoice\FinanceBundle\Repository\ReversalRequestRepository;
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantAwareInterface;
use Symfony\Bridge\Doctrine\IdGenerator\UlidGenerator;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Uid\Ulid;

/**
 * One person asks for a payment to be reversed, another decides. Nothing about the payment
 * changes until then. A decision is final: a refused payment can only be asked for again.
 */
#[ORM\Table(name: ReversalRequest::TABLE_NAME)]
#[ORM\Entity(repositoryClass: ReversalRequestRepository::class)]
#[ORM\Index(name: 'idx_finance_reversal_request_status', columns: ['company_id', 'status'])]
class ReversalRequest implements TenantAwareInterface
{
    final public const string TABLE_NAME = 'finance_reversal_requests';

    use CompanyAware;

    #[ORM\Column(name: 'id', type: UlidType::NAME)]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: UlidGenerator::class)]
    private ?Ulid $id = null;

    #[ORM\ManyToOne(targetEntity: Payment::class)]
    #[ORM\JoinColumn(name: 'payment_id', nullable: false, onDelete: 'RESTRICT')]
    private Payment $payment;

    #[ORM\ManyToOne(targetEntity: PaymentAllocation::class)]
    #[ORM\JoinColumn(name: 'allocation_id', nullable: true, onDelete: 'RESTRICT')]
    private ?PaymentAllocation $allocation;

    #[ORM\Column(name: 'amount', type: BigIntegerType::NAME)]
    private BigInteger $amount;

    #[ORM\Column(name: 'currency', type: Types::STRING, length: 3)]
    private string $currency;

    #[ORM\Column(name: 'reason', type: Types::TEXT)]
    private string $reason;

    #[ORM\Column(name: 'status', type: Types::STRING, length: 10, enumType: ReversalRequestStatus::class)]
    private ReversalRequestStatus $status = ReversalRequestStatus::Pending;

    #[ORM\Column(name: 'requested_by_id', type: Types::STRING, length: 40)]
    private string $requestedById;

    #[ORM\Column(name: 'requested_by_label', type: Types::STRING, length: 200)]
    private string $requestedByLabel;

    #[ORM\Column(name: 'asked_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $requestedAt;

    #[ORM\Column(name: 'decided_by_label', type: Types::STRING, length: 200, nullable: true)]
    private ?string $decidedByLabel = null;

    #[ORM\Column(name: 'decided_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $decidedAt = null;

    public function __construct(Payment $payment, ?PaymentAllocation $allocation, BigInteger $amount, string $reason, Actor $requestedBy, DateTimeImmutable $requestedAt)
    {
        $this->payment = $payment;
        $this->allocation = $allocation;
        $this->amount = $amount;
        $this->currency = (string) $payment->getCurrencyCode();
        $this->reason = $reason;
        $this->requestedById = $requestedBy->id;
        $this->requestedByLabel = $requestedBy->label;
        $this->requestedAt = $requestedAt;
    }

    public function decide(ReversalRequestStatus $status, Actor $by, DateTimeImmutable $at): void
    {
        if (! $this->isPending()) {
            throw FinanceException::because('This request has already been decided.');
        }

        $this->status = $status;
        $this->decidedByLabel = $by->label;
        $this->decidedAt = $at;
    }

    public function getId(): ?Ulid
    {
        return $this->id;
    }

    public function getPayment(): Payment
    {
        return $this->payment;
    }

    public function getPaymentId(): ?Ulid
    {
        return $this->payment->getId();
    }

    public function getAllocation(): ?PaymentAllocation
    {
        return $this->allocation;
    }

    public function getAmount(): BigInteger
    {
        return $this->amount;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    public function getStatus(): ReversalRequestStatus
    {
        return $this->status;
    }

    public function isPending(): bool
    {
        return ReversalRequestStatus::Pending === $this->status;
    }

    public function getRequestedBy(): Actor
    {
        return new Actor($this->requestedById, $this->requestedByLabel);
    }

    public function getRequestedByLabel(): string
    {
        return $this->requestedByLabel;
    }

    public function getRequestedAt(): DateTimeImmutable
    {
        return $this->requestedAt;
    }

    public function getDecidedByLabel(): ?string
    {
        return $this->decidedByLabel;
    }

    public function getDecidedAt(): ?DateTimeImmutable
    {
        return $this->decidedAt;
    }
}
