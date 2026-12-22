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
use SolidInvoice\FinanceBundle\Entity\ImmutableRecord;
use SolidInvoice\FinanceBundle\Entity\Receipt;
use SolidInvoice\LicensingBundle\Enum\DocumentKind;
use SolidInvoice\LicensingBundle\Repository\IssuedDocumentRepository;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantAwareInterface;
use Symfony\Bridge\Doctrine\IdGenerator\UlidGenerator;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Uid\Ulid;

/**
 * The PDF handed over for a licence or receipt. The file is stored privately; this record says
 * which template version produced it, what it states, and the hash that proves it is unaltered.
 */
#[ORM\Table(name: IssuedDocument::TABLE_NAME)]
#[ORM\Entity(repositoryClass: IssuedDocumentRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_issued_document_code', columns: ['company_id', 'verification_code'])]
class IssuedDocument implements ImmutableRecord, TenantAwareInterface
{
    final public const string TABLE_NAME = 'licensing_issued_documents';

    use CompanyAware;

    #[ORM\Column(name: 'id', type: UlidType::NAME)]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: UlidGenerator::class)]
    private ?Ulid $id = null;

    #[ORM\Column(name: 'kind', type: Types::STRING, length: 20, enumType: DocumentKind::class)]
    private DocumentKind $kind;

    #[ORM\Column(name: 'number', type: Types::STRING, length: 40)]
    private string $number;

    #[ORM\Column(name: 'verification_code', type: Types::STRING, length: 32)]
    private string $verificationCode;

    #[ORM\OneToOne(targetEntity: Licence::class)]
    #[ORM\JoinColumn(name: 'licence_id', nullable: true, onDelete: 'RESTRICT')]
    private ?Licence $licence;

    #[ORM\OneToOne(targetEntity: Receipt::class)]
    #[ORM\JoinColumn(name: 'receipt_id', nullable: true, onDelete: 'RESTRICT')]
    private ?Receipt $receipt;

    /** Zero means the built-in defaults, before any template was published. */
    #[ORM\Column(name: 'template_version', type: Types::INTEGER)]
    private int $templateVersion;

    /** @var array<string, string> what the document states, as printed */
    #[ORM\Column(name: 'facts', type: Types::JSON)]
    private array $facts;

    #[ORM\Column(name: 'storage_path', type: Types::STRING, length: 120)]
    private string $storagePath;

    #[ORM\Column(name: 'sha256', type: Types::STRING, length: 64)]
    private string $sha256;

    #[ORM\Column(name: 'issued_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $issuedAt;

    /**
     * @param array<string, string> $facts
     */
    public function __construct(DocumentKind $kind, string $number, string $verificationCode, Licence | Receipt $subject, int $templateVersion, array $facts, string $storagePath, string $sha256, DateTimeImmutable $issuedAt)
    {
        $this->kind = $kind;
        $this->number = $number;
        $this->verificationCode = $verificationCode;
        $this->licence = $subject instanceof Licence ? $subject : null;
        $this->receipt = $subject instanceof Receipt ? $subject : null;
        $this->templateVersion = $templateVersion;
        $this->facts = $facts;
        $this->storagePath = $storagePath;
        $this->sha256 = $sha256;
        $this->issuedAt = $issuedAt;
    }

    public function getId(): ?Ulid
    {
        return $this->id;
    }

    public function getKind(): DocumentKind
    {
        return $this->kind;
    }

    public function getNumber(): string
    {
        return $this->number;
    }

    public function getVerificationCode(): string
    {
        return $this->verificationCode;
    }

    public function getLicence(): ?Licence
    {
        return $this->licence;
    }

    public function getReceipt(): ?Receipt
    {
        return $this->receipt;
    }

    public function getClient(): ?Client
    {
        return $this->licence?->getClient() ?? $this->receipt?->getPayment()->getClient();
    }

    public function getTemplateVersion(): int
    {
        return $this->templateVersion;
    }

    /**
     * @return array<string, string>
     */
    public function getFacts(): array
    {
        return $this->facts;
    }

    public function getStoragePath(): string
    {
        return $this->storagePath;
    }

    public function getSha256(): string
    {
        return $this->sha256;
    }

    public function getIssuedAt(): DateTimeImmutable
    {
        return $this->issuedAt;
    }
}
