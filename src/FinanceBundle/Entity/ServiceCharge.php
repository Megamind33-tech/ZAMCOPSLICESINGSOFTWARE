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
use SolidInvoice\FinanceBundle\Enum\ServiceChargeStatus;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantAwareInterface;
use Symfony\Bridge\Doctrine\IdGenerator\UlidGenerator;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Uid\Ulid;
use function mb_substr;
use function sprintf;

/**
 * The share of one online payment that is passed on as the service charge. There is one for each
 * payment, so the same money is never charged twice.
 */
#[ORM\Table(name: ServiceCharge::TABLE_NAME)]
#[ORM\Entity]
#[ORM\UniqueConstraint(columns: ['payment_id'])]
class ServiceCharge implements TenantAwareInterface
{
    final public const string TABLE_NAME = 'finance_service_charges';

    use CompanyAware;

    #[ORM\Column(name: 'id', type: UlidType::NAME)]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: UlidGenerator::class)]
    private ?Ulid $id = null;

    #[ORM\ManyToOne(targetEntity: Payment::class)]
    #[ORM\JoinColumn(name: 'payment_id', nullable: false, onDelete: 'RESTRICT')]
    private Payment $payment;

    #[ORM\Column(name: 'amount', type: BigIntegerType::NAME)]
    private BigInteger $amount;

    #[ORM\Column(name: 'currency', type: Types::STRING, length: 3)]
    private string $currency;

    #[ORM\Column(name: 'status', type: Types::STRING, length: 10, enumType: ServiceChargeStatus::class)]
    private ServiceChargeStatus $status = ServiceChargeStatus::Due;

    /** How many transfers for it failed. Lenco keeps the reference of each, so the next one is new. */
    #[ORM\Column(name: 'failures', type: Types::INTEGER)]
    private int $failures = 0;

    #[ORM\Column(name: 'lenco_reference', type: Types::STRING, length: 100, nullable: true)]
    private ?string $lencoReference = null;

    /** Why it has not been sent yet, in Lenco's words. */
    #[ORM\Column(name: 'message', type: Types::STRING, length: 255, nullable: true)]
    private ?string $message = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'sent_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $sentAt = null;

    public function __construct(Payment $payment, BigInteger $amount, DateTimeImmutable $createdAt)
    {
        $this->payment = $payment;
        $this->amount = $amount;
        $this->currency = (string) $payment->getCurrencyCode();
        $this->createdAt = $createdAt;
    }

    public function getId(): ?Ulid
    {
        return $this->id;
    }

    public function getPayment(): Payment
    {
        return $this->payment;
    }

    public function getAmount(): BigInteger
    {
        return $this->amount;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getStatus(): ServiceChargeStatus
    {
        return $this->status;
    }

    public function getReference(): string
    {
        return sprintf('SC-%s%s', $this->payment->getReference(), 0 === $this->failures ? '' : '-' . ($this->failures + 1));
    }

    public function getLencoReference(): ?string
    {
        return $this->lencoReference;
    }

    public function getMessage(): ?string
    {
        return $this->message;
    }

    public function getSentAt(): ?DateTimeImmutable
    {
        return $this->sentAt;
    }

    public function sending(?string $lencoReference): void
    {
        $this->status = ServiceChargeStatus::Sending;
        $this->lencoReference = $lencoReference;
        $this->message = null;
    }

    public function sent(?string $lencoReference, DateTimeImmutable $at): void
    {
        $this->status = ServiceChargeStatus::Sent;
        $this->lencoReference = $lencoReference;
        $this->sentAt = $at;
        $this->message = null;
    }

    public function failed(?string $reason): void
    {
        ++$this->failures;
        $this->lencoReference = null;
        $this->notSent($reason);
    }

    /** Keeps why the last attempt went no further, without saying how the transfer stands. */
    public function note(string $reason): void
    {
        $this->message = mb_substr($reason, 0, 255);
    }

    public function notSent(?string $reason): void
    {
        $this->status = ServiceChargeStatus::Due;
        $this->message = null === $reason ? null : mb_substr($reason, 0, 255);
    }
}
