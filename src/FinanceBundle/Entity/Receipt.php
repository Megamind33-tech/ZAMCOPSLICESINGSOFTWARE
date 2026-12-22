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
use SolidInvoice\FinanceBundle\Enum\ReceiptType;
use SolidInvoice\FinanceBundle\Repository\ReceiptRepository;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantAwareInterface;
use Symfony\Bridge\Doctrine\IdGenerator\UlidGenerator;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Uid\Ulid;

/**
 * A numbered receipt for a verified payment. Numbers are sequential per company and never reused.
 * A payment that is still unverified can only get an acknowledgement, never a receipt.
 */
#[ORM\Table(name: Receipt::TABLE_NAME)]
#[ORM\Entity(repositoryClass: ReceiptRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_finance_receipt_number', columns: ['company_id', 'number'])]
#[ORM\UniqueConstraint(name: 'uniq_finance_receipt_payment_type', columns: ['payment_id', 'type', 'allocated_total'])]
class Receipt implements ImmutableRecord, TenantAwareInterface
{
    final public const string TABLE_NAME = 'finance_receipts';

    use CompanyAware;

    #[ORM\Column(name: 'id', type: UlidType::NAME)]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: UlidGenerator::class)]
    private ?Ulid $id = null;

    #[ORM\Column(name: 'number', type: Types::STRING, length: 40)]
    private string $number;

    #[ORM\Column(name: 'type', type: Types::STRING, length: 10, enumType: ReceiptType::class)]
    private ReceiptType $type;

    #[ORM\ManyToOne(targetEntity: Payment::class)]
    #[ORM\JoinColumn(name: 'payment_id', nullable: false, onDelete: 'RESTRICT')]
    private Payment $payment;

    /** The payment amount this receipt acknowledges. */
    #[ORM\Column(name: 'amount', type: BigIntegerType::NAME)]
    private BigInteger $amount;

    /** How much of the payment had been allocated when this receipt was issued. */
    #[ORM\Column(name: 'allocated_total', type: BigIntegerType::NAME)]
    private BigInteger $allocatedTotal;

    #[ORM\Column(name: 'currency', type: Types::STRING, length: 3)]
    private string $currency;

    #[ORM\Column(name: 'issued_by_id', type: Types::STRING, length: 40)]
    private string $issuedById;

    #[ORM\Column(name: 'issued_by_label', type: Types::STRING, length: 200)]
    private string $issuedByLabel;

    #[ORM\Column(name: 'issued_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $issuedAt;

    public function __construct(string $number, ReceiptType $type, Payment $payment, BigInteger $amount, BigInteger $allocatedTotal, string $currency, string $issuedById, string $issuedByLabel, DateTimeImmutable $issuedAt)
    {
        $this->number = $number;
        $this->type = $type;
        $this->payment = $payment;
        $this->amount = $amount;
        $this->allocatedTotal = $allocatedTotal;
        $this->currency = $currency;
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

    public function getType(): ReceiptType
    {
        return $this->type;
    }

    public function getPayment(): Payment
    {
        return $this->payment;
    }

    public function getAmount(): BigInteger
    {
        return $this->amount;
    }

    public function getAllocatedTotal(): BigInteger
    {
        return $this->allocatedTotal;
    }

    public function getIssuedByLabel(): string
    {
        return $this->issuedByLabel;
    }

    public function getIssuedAt(): DateTimeImmutable
    {
        return $this->issuedAt;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }
}
