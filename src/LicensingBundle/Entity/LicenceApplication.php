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
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\LicensingBundle\Enum\ApplicationStatus;
use SolidInvoice\LicensingBundle\Exception\LicensingException;
use SolidInvoice\LicensingBundle\Repository\LicenceApplicationRepository;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantAwareInterface;
use Symfony\Bridge\Doctrine\IdGenerator\UlidGenerator;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Uid\Ulid;
use function sprintf;

#[ORM\Table(name: LicenceApplication::TABLE_NAME)]
#[ORM\Entity(repositoryClass: LicenceApplicationRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_licence_application_number', columns: ['company_id', 'number'])]
class LicenceApplication implements TenantAwareInterface
{
    final public const string TABLE_NAME = 'licensing_applications';

    use CompanyAware;

    #[ORM\Column(name: 'id', type: UlidType::NAME)]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: UlidGenerator::class)]
    private ?Ulid $id = null;

    #[ORM\Column(name: 'number', type: Types::STRING, length: 40)]
    private string $number;

    #[ORM\ManyToOne(targetEntity: Client::class)]
    #[ORM\JoinColumn(name: 'client_id', nullable: false, onDelete: 'RESTRICT')]
    private Client $client;

    #[ORM\ManyToOne(targetEntity: LicenceType::class)]
    #[ORM\JoinColumn(name: 'licence_type_id', nullable: false, onDelete: 'RESTRICT')]
    private LicenceType $licenceType;

    #[ORM\Column(name: 'units', type: Types::INTEGER)]
    private int $units;

    /**
     * What the applicant said, for a type with a tariff.
     *
     * @var array<string, bool|int|string>|null
     */
    #[ORM\Column(name: 'answers', type: Types::JSON, nullable: true)]
    private ?array $answers;

    #[ORM\Column(name: 'status', type: Types::STRING, length: 20, enumType: ApplicationStatus::class)]
    private ApplicationStatus $status = ApplicationStatus::Draft;

    #[ORM\ManyToOne(targetEntity: Invoice::class)]
    #[ORM\JoinColumn(name: 'invoice_id', nullable: true, onDelete: 'RESTRICT')]
    private ?Invoice $invoice = null;

    #[ORM\ManyToOne(targetEntity: Licence::class)]
    #[ORM\JoinColumn(name: 'renews_licence_id', nullable: true, onDelete: 'RESTRICT')]
    private ?Licence $renews = null;

    #[ORM\Column(name: 'submitted_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $submittedAt = null;

    /**
     * @param array<string, bool|int|string>|null $answers
     */
    public function __construct(string $number, Client $client, LicenceType $licenceType, int $units, ?Licence $renews = null, ?array $answers = null)
    {
        if ($units < 1) {
            throw LicensingException::because('An application must cover at least one ' . $licenceType->getUnitLabel() . '.');
        }

        $this->number = $number;
        $this->client = $client;
        $this->licenceType = $licenceType;
        $this->units = $units;
        $this->renews = $renews;
        $this->answers = $answers;
    }

    public function getId(): ?Ulid
    {
        return $this->id;
    }

    public function getNumber(): string
    {
        return $this->number;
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

    /**
     * @return array<string, bool|int|string>
     */
    public function getAnswers(): array
    {
        return $this->answers ?? [];
    }

    public function getStatus(): ApplicationStatus
    {
        return $this->status;
    }

    public function getInvoice(): ?Invoice
    {
        return $this->invoice;
    }

    public function getRenews(): ?Licence
    {
        return $this->renews;
    }

    public function getSubmittedAt(): ?DateTimeImmutable
    {
        return $this->submittedAt;
    }

    /** @param list<ApplicationStatus> $from */
    public function transition(ApplicationStatus $to, array $from, ?DateTimeImmutable $at = null): void
    {
        if (! \in_array($this->status, $from, true)) {
            throw LicensingException::because(sprintf('Application %s is %s and cannot become %s.', $this->number, $this->status->value, $to->value));
        }

        $this->status = $to;

        if (ApplicationStatus::Submitted === $to) {
            $this->submittedAt = $at;
        }
    }

    public function attachInvoice(Invoice $invoice): void
    {
        if (null !== $this->invoice) {
            throw LicensingException::because('This application has already been invoiced.');
        }

        $this->invoice = $invoice;
    }
}
