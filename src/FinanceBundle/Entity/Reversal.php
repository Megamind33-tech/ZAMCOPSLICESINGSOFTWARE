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
use SolidInvoice\FinanceBundle\Repository\ReversalRepository;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantAwareInterface;
use Symfony\Bridge\Doctrine\IdGenerator\UlidGenerator;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Uid\Ulid;

/**
 * Takes money back out of a confirmed payment. The payment and its allocations are never touched:
 * the reversal is a new record that nets against them. Without an allocation it reverses the
 * unallocated (customer credit) part of the payment.
 */
#[ORM\Table(name: Reversal::TABLE_NAME)]
#[ORM\Entity(repositoryClass: ReversalRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_finance_reversal_number', columns: ['company_id', 'number'])]
#[ORM\UniqueConstraint(name: 'uniq_finance_reversal_idempotency', columns: ['company_id', 'idempotency_key'])]
class Reversal implements ImmutableRecord, TenantAwareInterface
{
    final public const string TABLE_NAME = 'finance_reversals';

    use CompanyAware;

    #[ORM\Column(name: 'id', type: UlidType::NAME)]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: UlidGenerator::class)]
    private ?Ulid $id = null;

    #[ORM\Column(name: 'number', type: Types::STRING, length: 40)]
    private string $number;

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

    #[ORM\Column(name: 'idempotency_key', type: Types::STRING, length: 100)]
    private string $idempotencyKey;

    #[ORM\Column(name: 'requested_by_id', type: Types::STRING, length: 40)]
    private string $requestedById;

    #[ORM\Column(name: 'requested_by_label', type: Types::STRING, length: 200)]
    private string $requestedByLabel;

    #[ORM\Column(name: 'approved_by_id', type: Types::STRING, length: 40)]
    private string $approvedById;

    #[ORM\Column(name: 'approved_by_label', type: Types::STRING, length: 200)]
    private string $approvedByLabel;

    #[ORM\Column(name: 'reversed_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $reversedAt;

    public function __construct(string $number, Payment $payment, ?PaymentAllocation $allocation, BigInteger $amount, string $currency, string $reason, string $idempotencyKey, string $requestedById, string $requestedByLabel, string $approvedById, string $approvedByLabel, DateTimeImmutable $reversedAt)
    {
        $this->number = $number;
        $this->payment = $payment;
        $this->allocation = $allocation;
        $this->amount = $amount;
        $this->currency = $currency;
        $this->reason = $reason;
        $this->idempotencyKey = $idempotencyKey;
        $this->requestedById = $requestedById;
        $this->requestedByLabel = $requestedByLabel;
        $this->approvedById = $approvedById;
        $this->approvedByLabel = $approvedByLabel;
        $this->reversedAt = $reversedAt;
    }

    public function getId(): ?Ulid
    {
        return $this->id;
    }

    public function getNumber(): string
    {
        return $this->number;
    }

    public function getPayment(): Payment
    {
        return $this->payment;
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
}
