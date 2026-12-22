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
use SolidInvoice\CoreBundle\Traits\Entity\CompanyAware;
use SolidInvoice\LicensingBundle\Enum\DocumentKind;
use SolidInvoice\LicensingBundle\Repository\DocumentTemplateRepository;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantAwareInterface;
use Symfony\Bridge\Doctrine\IdGenerator\UlidGenerator;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Uid\Ulid;

/**
 * Operator-editable look and wording of a receipt or licence. Templates are versioned: editing
 * creates a new version, and every issued document records the version it was rendered with,
 * so reprinting an old document never changes its wording.
 */
#[ORM\Table(name: DocumentTemplate::TABLE_NAME)]
#[ORM\Entity(repositoryClass: DocumentTemplateRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_document_template_version', columns: ['company_id', 'kind', 'version'])]
class DocumentTemplate implements TenantAwareInterface
{
    final public const string TABLE_NAME = 'licensing_document_templates';

    use CompanyAware;

    #[ORM\Column(name: 'id', type: UlidType::NAME)]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: UlidGenerator::class)]
    private ?Ulid $id = null;

    #[ORM\Column(name: 'kind', type: Types::STRING, length: 20, enumType: DocumentKind::class)]
    private DocumentKind $kind;

    #[ORM\Column(name: 'version', type: Types::INTEGER)]
    private int $version;

    /** @var array<string, string> */
    #[ORM\Column(name: 'settings', type: Types::JSON)]
    private array $settings;

    #[ORM\Column(name: 'active', type: Types::BOOLEAN)]
    private bool $active = true;

    #[ORM\Column(name: 'created_by', type: Types::STRING, length: 200)]
    private string $createdBy;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    /** @param array<string, string> $settings */
    public function __construct(DocumentKind $kind, int $version, array $settings, string $createdBy, DateTimeImmutable $createdAt)
    {
        $this->kind = $kind;
        $this->version = $version;
        $this->settings = $settings;
        $this->createdBy = $createdBy;
        $this->createdAt = $createdAt;
    }

    public function getId(): ?Ulid
    {
        return $this->id;
    }

    public function getKind(): DocumentKind
    {
        return $this->kind;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    /** @return array<string, string> */
    public function getSettings(): array
    {
        return $this->settings;
    }

    public function getCreatedBy(): string
    {
        return $this->createdBy;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function retire(): void
    {
        $this->active = false;
    }
}
