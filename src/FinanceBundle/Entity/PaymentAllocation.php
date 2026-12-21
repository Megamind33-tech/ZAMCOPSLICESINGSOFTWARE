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
use Brick\Math\BigInteger;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use SolidInvoice\CoreBundle\Doctrine\Type\BigIntegerType;
use SolidInvoice\CoreBundle\Traits\Entity\CompanyAware;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantAwareInterface;
use Symfony\Bridge\Doctrine\IdGenerator\UlidGenerator;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Uid\Ulid;
use SolidInvoice\FinanceBundle\Repository\PaymentAllocationRepository;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\PaymentBundle\Entity\Payment;

/**
 * Part of one verified payment applied to one invoice. Many payments can feed one invoice and
 * one payment can feed many invoices. Never edited: a mistake is undone by a Reversal.
 */
#[ORM\Table(name: PaymentAllocation::TABLE_NAME)]
#[ORM\Entity(repositoryClass: PaymentAllocationRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_finance_allocation_idempotency', columns: ['company_id', 'idempotency_key'])]
#[ORM\Index(name: 'idx_finance_allocation_invoice', columns: ['invoice_id'])]
#[ORM\Index(name: 'idx_finance_allocation_payment', columns: ['payment_id'])]
class PaymentAllocation implements ImmutableRecord, TenantAwareInterface
{
    final public const string TABLE_NAME = 'finance_payment_allocations';

    use CompanyAware;

    #[ORM\Column(name: 'id', type: UlidType::NAME)]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: UlidGenerator::class)]
    private ?Ulid $id = null;

    #[ORM\ManyToOne(targetEntity: Payment::class)]
    #[ORM\JoinColumn(name: 'payment_id', nullable: false, onDelete: 'RESTRICT')]
    private Payment $payment;

    #[ORM\ManyToOne(targetEntity: Invoice::class)]
    #[ORM\JoinColumn(name: 'invoice_id', nullable: false, onDelete: 'RESTRICT')]
    private Invoice $invoice;

    #[ORM\Column(name: 'amount', type: BigIntegerType::NAME)]
    private BigInteger $amount;

    #[ORM\Column(name: 'currency', type: Types::STRING, length: 3)]
    private string $currency;

    /** The same key can never allocate twice, so a retried request is harmless. */
    #[ORM\Column(name: 'idempotency_key', type: Types::STRING, length: 100)]
    private string $idempotencyKey;

    #[ORM\Column(name: 'allocated_by_id', type: Types::STRING, length: 40)]
    private string $allocatedById;

    #[ORM\Column(name: 'allocated_by_label', type: Types::STRING, length: 200)]
    private string $allocatedByLabel;

    #[ORM\Column(name: 'allocated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $allocatedAt;

    public function __construct(Payment $payment, Invoice $invoice, BigInteger $amount, string $currency, string $idempotencyKey, string $allocatedById, string $allocatedByLabel, DateTimeImmutable $allocatedAt)
    {
        $this->payment = $payment;
        $this->invoice = $invoice;
        $this->amount = $amount;
        $this->currency = $currency;
        $this->idempotencyKey = $idempotencyKey;
        $this->allocatedById = $allocatedById;
        $this->allocatedByLabel = $allocatedByLabel;
        $this->allocatedAt = $allocatedAt;
    }

    public function getId(): ?Ulid
    {
        return $this->id;
    }

    public function getPayment(): Payment
    {
        return $this->payment;
    }

    public function getInvoice(): Invoice
    {
        return $this->invoice;
    }

    public function getAmount(): BigInteger
    {
        return $this->amount;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getIdempotencyKey(): string
    {
        return $this->idempotencyKey;
    }
}
