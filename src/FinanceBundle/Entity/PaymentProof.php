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
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantAwareInterface;
use Symfony\Bridge\Doctrine\IdGenerator\UlidGenerator;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Uid\Ulid;
use function is_resource;
use function stream_get_contents;

/**
 * The proof of payment (deposit slip, bank advice, receipt of cash) for one payment recorded by hand.
 * It is kept in the database, so the backup of the database keeps it too, and is never replaced.
 */
#[ORM\Table(name: PaymentProof::TABLE_NAME)]
#[ORM\Entity]
#[ORM\UniqueConstraint(columns: ['payment_id'])]
class PaymentProof implements TenantAwareInterface
{
    final public const string TABLE_NAME = 'finance_payment_proofs';

    use CompanyAware;

    #[ORM\Column(name: 'id', type: UlidType::NAME)]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: UlidGenerator::class)]
    private ?Ulid $id = null;

    #[ORM\ManyToOne(targetEntity: Payment::class)]
    #[ORM\JoinColumn(name: 'payment_id', nullable: false, onDelete: 'CASCADE')]
    private Payment $payment;

    #[ORM\Column(name: 'mime_type', type: Types::STRING, length: 100)]
    private string $mimeType;

    #[ORM\Column(name: 'sha256', type: Types::STRING, length: 64)]
    private string $sha256;

    /** @var resource|string */
    #[ORM\Column(name: 'content', type: Types::BLOB, length: 16_777_215)]
    private mixed $content;

    #[ORM\Column(name: 'uploaded_by', type: Types::STRING, length: 190)]
    private string $uploadedBy;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    public function __construct(Payment $payment, string $content, string $mimeType, string $sha256, string $uploadedBy, DateTimeImmutable $createdAt)
    {
        $this->payment = $payment;
        $this->setCompany($payment->getCompany());
        $this->content = $content;
        $this->mimeType = $mimeType;
        $this->sha256 = $sha256;
        $this->uploadedBy = $uploadedBy;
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

    public function getContent(): string
    {
        if (is_resource($this->content)) {
            return (string) stream_get_contents($this->content, null, 0);
        }

        return $this->content;
    }

    public function getMimeType(): string
    {
        return $this->mimeType;
    }

    public function getSha256(): string
    {
        return $this->sha256;
    }

    public function getUploadedBy(): string
    {
        return $this->uploadedBy;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }
}
