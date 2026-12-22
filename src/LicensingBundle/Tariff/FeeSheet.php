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

namespace SolidInvoice\LicensingBundle\Tariff;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use Money\Currency;
use Money\Money;
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidInvoice\LicensingBundle\Exception\LicensingException;
use SolidInvoice\MoneyBundle\Formatter\MoneyFormatterInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use function intdiv;
use function max;
use function min;
use function number_format;
use function rtrim;

/**
 * Adds up a fee line by line. Every line says which rate it used, so the fee can be explained.
 *
 * @internal
 */
final class FeeSheet
{
    /**
     * @var list<array{label: string, detail: string, amount: string}>
     */
    private array $lines = [];

    private BigInteger $total;

    public function __construct(
        private readonly LicenceType $type,
        private readonly TranslatorInterface $translator,
        private readonly MoneyFormatterInterface $formatter,
    ) {
        $this->total = BigInteger::zero();
    }

    public function getTotal(): BigInteger
    {
        return $this->total;
    }

    /**
     * @return list<array{label: string, detail: string, amount: string}>
     */
    public function getLines(): array
    {
        return $this->lines;
    }

    /**
     * A tariff the Chief Licensing Officer added: a base fee and a fee per unit.
     */
    public function plain(int $units): void
    {
        if ($this->type->getBaseFee()->isPositive()) {
            $this->add($this->translator->trans('licence.type.base_fee'), '', $this->type->getBaseFee());
        }

        if ($this->type->getUnitFee()->isPositive()) {
            $this->add($this->translator->trans('licence.fee.per_unit', ['%unit%' => $this->type->getUnitLabel()]), $units . ' × ' . $this->money($this->type->getUnitFee()), $this->type->getUnitFee()->multipliedBy($units));
        }
    }

    public function fixed(string $rate): void
    {
        $this->add($this->label($rate), '', $this->rate($rate));
    }

    public function each(string $rate, int $quantity): void
    {
        if ($quantity > 0) {
            $this->add($this->label($rate), $quantity . ' × ' . $this->money($this->rate($rate)), $this->rate($rate)->multipliedBy($quantity));
        }
    }

    /**
     * Each part of the quantity at its own rate, the way income tax bands work.
     *
     * @param array<string, int|null> $steps rate => up to and including, null for the rest
     */
    public function steps(int $quantity, array $steps, int $per = 1): void
    {
        $from = 0;

        foreach ($steps as $rate => $to) {
            $part = max(0, min($quantity, $to ?? $quantity) - $from);
            $this->each($rate, intdiv($part + $per - 1, $per));
            $from = $to ?? $quantity;
        }
    }

    /**
     * One fee for the whole quantity.
     *
     * @param array<string, int> $bands rate => from this quantity on, highest first, ending in 0
     */
    public function band(int $quantity, array $bands): void
    {
        foreach ($bands as $rate => $from) {
            if ($quantity >= $from) {
                $this->fixed($rate);

                return;
            }
        }
    }

    public function percentOf(string $rate, BigInteger $amount): void
    {
        $this->add($this->label($rate), $this->percent($rate) . ' × ' . $this->money($amount), $this->share($rate, $amount));
    }

    /**
     * A share of the revenue, but never less than a fixed fee.
     */
    public function percentOrFixed(string $percent, BigInteger $amount, string $fixed): void
    {
        $this->share($percent, $amount)->isGreaterThan($this->rate($fixed)) ? $this->percentOf($percent, $amount) : $this->fixed($fixed);
    }

    /**
     * An hourly rate for every 25 employees. Up to 25 pay for their share of it, above that every 25 begun counts.
     */
    public function employees(string $rate, int $employees, int $hours, int $days): void
    {
        $hundredths = $employees < 25 ? $employees * 4 : intdiv($employees + 24, 25) * 100;
        $amount = $this->rate($rate)->multipliedBy($hundredths)->multipliedBy($hours * $days)->dividedBy(100, RoundingMode::HalfUp);

        if ($amount->isPositive()) {
            $this->add($this->label($rate), $this->translator->trans('licence.fee.employees', ['%employees%' => $employees, '%hours%' => $hours, '%days%' => $days]), $amount);
        }
    }

    public function atLeast(string $rate): void
    {
        if ($this->total->isLessThan($this->rate($rate))) {
            $this->add($this->label($rate), $this->translator->trans('licence.fee.raised_to', ['%amount%' => $this->money($this->rate($rate))]), $this->rate($rate)->minus($this->total));
        }
    }

    /**
     * @param int $index in hundredths of a percent: 10000 leaves the fee as it is
     */
    public function priceIndex(int $index): void
    {
        $adjusted = $this->total->multipliedBy($index)->dividedBy(10_000, RoundingMode::HalfUp);

        if (! $adjusted->isEqualTo($this->total)) {
            $this->add($this->translator->trans('licence.fee.price_index'), $this->decimals($index), $adjusted->minus($this->total));
        }
    }

    public function double(): void
    {
        $this->add($this->translator->trans('licence.fee.unlicensed'), '× 2', $this->total);
    }

    /**
     * @param int $share in hundredths of a percent
     */
    public function discount(int $share): void
    {
        $this->add($this->translator->trans('licence.fee.discount'), $this->decimals($share), $this->total->multipliedBy($share)->dividedBy(10_000, RoundingMode::HalfUp)->negated());
    }

    private function add(string $label, string $detail, BigInteger $amount): void
    {
        $this->lines[] = ['label' => $label, 'detail' => $detail, 'amount' => (string) $amount];
        $this->total = $this->total->plus($amount);
    }

    private function rate(string $rate): BigInteger
    {
        return BigInteger::of($this->type->getRates()[$rate] ?? throw LicensingException::because('This tariff has no rate for "' . $this->label($rate) . '".'));
    }

    private function share(string $rate, BigInteger $amount): BigInteger
    {
        return BigDecimal::of($amount)->multipliedBy($this->rate($rate))->dividedBy(10_000, 0, RoundingMode::HalfUp)->toBigInteger();
    }

    private function label(string $rate): string
    {
        return $this->translator->trans('licence.rate.' . $rate);
    }

    private function percent(string $rate): string
    {
        return $this->decimals($this->rate($rate)->toInt());
    }

    private function decimals(int $hundredths): string
    {
        return rtrim(rtrim(number_format($hundredths / 100, 2, '.', ''), '0'), '.') . '%';
    }

    private function money(BigInteger $amount): string
    {
        return $this->formatter->format(new Money((string) $amount, new Currency($this->type->getCurrency())));
    }
}
