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

use Brick\Math\BigInteger;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use SolidInvoice\CoreBundle\Doctrine\Type\BigIntegerType;
use SolidInvoice\CoreBundle\Traits\Entity\CompanyAware;
use SolidInvoice\LicensingBundle\Repository\LicenceTypeRepository;
use SolidInvoice\LicensingBundle\Tariff\Question;
use SolidInvoice\LicensingBundle\Tariff\Tariff;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantAwareInterface;
use Symfony\Bridge\Doctrine\IdGenerator\UlidGenerator;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Uid\Ulid;
use function in_array;

/**
 * A kind of licence and its tariff: a base fee plus an optional per-unit fee (vehicles, premises...).
 * Amounts are integer minor units.
 */
#[ORM\Table(name: LicenceType::TABLE_NAME)]
#[ORM\Entity(repositoryClass: LicenceTypeRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_licence_type_code', columns: ['company_id', 'code'])]
class LicenceType implements TenantAwareInterface
{
    final public const string TABLE_NAME = 'licensing_licence_types';

    use CompanyAware;

    #[ORM\Column(name: 'id', type: UlidType::NAME)]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: UlidGenerator::class)]
    private ?Ulid $id = null;

    #[ORM\Column(name: 'code', type: Types::STRING, length: 20)]
    private string $code;

    #[ORM\Column(name: 'name', type: Types::STRING, length: 150)]
    private string $name;

    #[ORM\Column(name: 'currency', type: Types::STRING, length: 3)]
    private string $currency;

    #[ORM\Column(name: 'base_fee', type: BigIntegerType::NAME)]
    private BigInteger $baseFee;

    #[ORM\Column(name: 'unit_fee', type: BigIntegerType::NAME)]
    private BigInteger $unitFee;

    #[ORM\Column(name: 'unit_label', type: Types::STRING, length: 40)]
    private string $unitLabel = 'unit';

    /**
     * The ZAMCOPS tariff the fee is worked out with, or null for a base fee plus a fee per unit.
     */
    #[ORM\Column(name: 'tariff', type: Types::STRING, length: 20, nullable: true, enumType: Tariff::class)]
    private ?Tariff $tariff = null;

    /**
     * @var array<string, int>|null as in {@see Tariff::getDefaultRates()}
     */
    #[ORM\Column(name: 'rates', type: Types::JSON, nullable: true)]
    private ?array $rates = null;

    /** In hundredths of a percent: 10000 charges the rates as they are. */
    #[ORM\Column(name: 'price_index', type: Types::INTEGER, options: ['default' => 10_000])]
    private int $priceIndex = 10_000;

    #[ORM\Column(name: 'validity_months', type: Types::INTEGER)]
    private int $validityMonths = 12;

    #[ORM\Column(name: 'payment_required_before_issue', type: Types::BOOLEAN)]
    private bool $paymentRequiredBeforeIssue = true;

    #[ORM\Column(name: 'active', type: Types::BOOLEAN)]
    private bool $active = true;

    public function __construct(string $code, string $name, string $currency, BigInteger $baseFee, BigInteger $unitFee, int $validityMonths, string $unitLabel = 'unit', bool $paymentRequiredBeforeIssue = true)
    {
        $this->code = $code;
        $this->name = $name;
        $this->currency = $currency;
        $this->baseFee = $baseFee;
        $this->unitFee = $unitFee;
        $this->validityMonths = $validityMonths;
        $this->unitLabel = $unitLabel;
        $this->paymentRequiredBeforeIssue = $paymentRequiredBeforeIssue;
    }

    public static function forTariff(Tariff $tariff, string $currency): self
    {
        $type = new self($tariff->value, $tariff->getName(), $currency, BigInteger::zero(), BigInteger::zero(), 12, $tariff->getUnitLabel());
        $type->tariff = $tariff;
        $type->rates = $tariff->getDefaultRates();

        return $type;
    }

    public function getId(): ?Ulid
    {
        return $this->id;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getBaseFee(): BigInteger
    {
        return $this->baseFee;
    }

    public function getUnitFee(): BigInteger
    {
        return $this->unitFee;
    }

    public function getTariff(): ?Tariff
    {
        return $this->tariff;
    }

    /**
     * What has to be known to work out the fee.
     *
     * @return list<Question>
     */
    public function getQuestions(): array
    {
        return $this->tariff?->getQuestions() ?? [new Question('units'), ...Tariff::getCommonQuestions()];
    }

    /**
     * The question whose answer is how many units the licence covers, if there is one.
     */
    public function getUnitsQuestion(): ?string
    {
        return $this->tariff instanceof Tariff ? $this->tariff->getUnitsQuestion() : 'units';
    }

    /**
     * @return array<string, int>
     */
    public function getRates(): array
    {
        return ($this->rates ?? []) + ($this->tariff?->getDefaultRates() ?? []);
    }

    /**
     * Whether one of the tariff's fees still has to be decided. Nobody can be charged it until then.
     */
    public function hasUnsetRate(): bool
    {
        return $this->tariff instanceof Tariff && in_array(0, $this->getRates(), true);
    }

    /**
     * @param array<string, int> $rates
     */
    public function setRates(array $rates): void
    {
        // Existing applications keep the fee they were quoted, as with reprice().
        $this->rates = $rates;
    }

    public function getPriceIndex(): int
    {
        return $this->priceIndex;
    }

    public function setPriceIndex(int $priceIndex): void
    {
        $this->priceIndex = $priceIndex;
    }

    public function getUnitLabel(): string
    {
        return $this->unitLabel;
    }

    public function getValidityMonths(): int
    {
        return $this->validityMonths;
    }

    public function isPaymentRequiredBeforeIssue(): bool
    {
        return $this->paymentRequiredBeforeIssue;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function deactivate(): void
    {
        $this->active = false;
    }

    public function activate(): void
    {
        $this->active = true;
    }

    public function describe(string $name, string $unitLabel, int $validityMonths, bool $paymentRequiredBeforeIssue): void
    {
        $this->name = $name;
        $this->unitLabel = $unitLabel;
        $this->validityMonths = $validityMonths;
        $this->paymentRequiredBeforeIssue = $paymentRequiredBeforeIssue;
    }

    public function reprice(BigInteger $baseFee, BigInteger $unitFee): void
    {
        // Existing applications keep the fee they were quoted: it is snapshotted on the assessment.
        $this->baseFee = $baseFee;
        $this->unitFee = $unitFee;
    }
}
