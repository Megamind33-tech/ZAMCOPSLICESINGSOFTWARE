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

use Brick\Math\BigInteger;
use Brick\Math\BigNumber;
use Brick\Math\RoundingMode;
use DateTimeImmutable;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidInvoice\LicensingBundle\Exception\LicensingException;
use SolidInvoice\MoneyBundle\Formatter\MoneyFormatterInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use function in_array;
use function is_bool;
use function is_int;
use function is_string;

/**
 * Works out a licence fee from a tariff and the answers about the premises. This is the only place
 * where a fee comes from: nobody types one in.
 *
 * Order: the tariff itself including its minimum, then the price index, then doubling for music
 * used without a licence, then the discount.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\TariffTest
 */
final readonly class TariffCalculator
{
    /** 5%, in hundredths of a percent */
    private const int DISCOUNT = 500;

    public function __construct(
        private TranslatorInterface $translator,
        private MoneyFormatterInterface $formatter,
    ) {
    }

    /**
     * Whether a shop belongs to a chain, which has a higher minimum fee, is known and not a matter of opinion.
     * A chain pays the full fee of each of its shops, without a discount (owner's decision).
     *
     * @param array<array-key, mixed> $answers
     *
     * @return array<array-key, mixed>
     */
    public static function withChain(?Client $client, LicenceType $type, array $answers): array
    {
        if (true !== $client?->isPartOfChain()) {
            return $answers;
        }

        return ['discount' => false, ...(Tariff::Shops === $type->getTariff() ? ['chain_store' => true] : [])] + $answers;
    }

    /**
     * @param array<array-key, mixed> $answers
     *
     * @throws LicensingException when an answer is missing, or the tariff has no fee for them
     */
    public function calculate(LicenceType $type, array $answers): FeeCalculation
    {
        $tariff = $type->getTariff();
        $answers = $this->normalise($type, $answers);
        $sheet = new FeeSheet($type, $this->translator, $this->formatter);
        $tariff instanceof Tariff ? $this->apply($tariff, $answers, $sheet) : $sheet->plain($this->int($answers, 'units'));

        // Only a type that does not have to be paid for may cost nothing.
        if (! $sheet->getTotal()->isPositive() && ($tariff instanceof Tariff || $type->isPaymentRequiredBeforeIssue())) {
            throw LicensingException::because('The tariff has no fee for these answers yet. The Chief Licensing Officer has to set it under Tariffs.');
        }

        $sheet->priceIndex($type->getPriceIndex());

        if (true === $answers['music_started'] && false === $answers['new_registration']) {
            $sheet->double();
        }

        if (true === $answers['discount']) {
            $sheet->discount(self::DISCOUNT);
        }

        $units = $type->getUnitsQuestion();

        return new FeeCalculation(
            $sheet->getTotal(),
            null === $units ? 1 : $this->int($answers, $units),
            $answers,
            $sheet->getLines(),
        );
    }

    /**
     * @param array<string, bool|int|string> $a
     */
    private function apply(Tariff $tariff, array $a, FeeSheet $sheet): void
    {
        switch ($tariff) {
            case Tariff::Shops:
                $area = $this->int($a, 'area');
                $sheet->steps($area, ['area_to_200' => 200, 'area_to_400' => 400], 25);
                $sheet->each('area_over_400', intdiv(max(0, $area - 400) + 49, 50));
                $sheet->employees('employees', $this->int($a, 'employees'), $this->int($a, 'hours_per_day'), $this->int($a, 'days_per_year'));
                $sheet->atLeast(true === $a['chain_store'] ? 'chain_minimum' : 'shop_minimum');

                break;
            case Tariff::ShoppingCentres:
                $sheet->each('centre_speaker', $this->int($a, 'speakers'));

                break;
            case Tariff::Nightclubs:
                $capacity = $this->int($a, 'capacity');
                $fixed = match (true) {
                    'disco_mobile' === $a['disco'] => 'disco_mobile',
                    $capacity >= 50 => 'disco_50',
                    $capacity >= 30 => 'disco_30',
                    default => 'disco_under_30',
                };
                $sheet->percentOrFixed('revenue_percent', $this->money($a, 'gross_revenue'), $fixed);

                break;
            case Tariff::Restaurants:
                $kind = (string) $a['restaurant'];
                $sheet->steps($this->int($a, 'seats'), [$kind . '_seats_50' => 50, $kind . '_seats_75' => 75, $kind . '_seats_100' => 100, $kind . '_seats_more' => null]);
                $sheet->atLeast($kind . '_minimum');

                break;
            case Tariff::Events:
                $sheet->steps($this->int($a, 'capacity'), ['people_50' => 50, 'people_75' => 75, 'people_100' => 100, 'people_more' => null]);

                break;
            case Tariff::Bars:
                $kind = (string) $a['bar'];
                $sheet->band($this->int($a, 'capacity'), [$kind . '_60' => 60, $kind . '_40' => 40, $kind . '_15' => 15, $kind . '_under_15' => 0]);

                break;
            case Tariff::Casinos:
                $kind = (string) $a['casino'];
                $sheet->band($this->int($a, 'capacity'), [$kind . '_60' => 60, $kind . '_under_60' => 0]);

                break;
            case Tariff::JukeBoxes:
                $sheet->each('machine', $this->int($a, 'machines'));

                break;
            case Tariff::OpenPlaces:
                $sheet->each('open_place_speaker', $this->int($a, 'speakers'));

                break;
            case Tariff::Exhibitions:
                $sheet->each('exhibition_day', $this->int($a, 'days'));

                break;
            case Tariff::Hotels:
                if ('hotel' === $a['establishment']) {
                    $sheet->band($this->int($a, 'rooms'), ['hotel_over_200' => 201, 'hotel_151' => 151, 'hotel_101' => 101, 'hotel_51' => 51, 'hotel_to_50' => 0]);
                } else {
                    match ((int) $a['has_bar'] + (int) $a['has_restaurant']) {
                        2 => $sheet->fixed('lodge_bar_and_restaurant'),
                        1 => $sheet->fixed('lodge_bar_or_restaurant'),
                        default => $sheet->band($this->int($a, 'rooms'), ['lodge_rooms_over_200' => 201, 'lodge_rooms_151' => 151, 'lodge_rooms_101' => 101, 'lodge_rooms_51' => 51, 'lodge_rooms_to_50' => 0]),
                    };
                }

                break;
            case Tariff::Radio:
                $this->radio($a, $sheet);

                break;
            case Tariff::Television:
                $sheet->percentOrFixed($a['tv_station'] . '_percent', $this->money($a, 'airtime_revenue'), (string) $a['tv_station']);

                break;
            case Tariff::PublicTransport:
                $sheet->each($a['billing'] . '_' . $a['vehicle'], $this->int($a, 'vehicles'));

                break;
            case Tariff::Salons:
                $sheet->fixed((string) $a['salon']);

                break;
            case Tariff::Aircraft:
                $sheet->each((string) $a['flight'], $this->int($a, 'aircraft'));

                break;
            case Tariff::Ringtones:
                $sheet->percentOf('performance_percent', $this->money($a, 'gross_receipts'));
                $sheet->percentOf('mechanical_percent', $this->money($a, 'gross_receipts'));

                break;
            case Tariff::Roadhouses:
                'parking_3' === $a['parking'] ? $sheet->fixed('parking_3') : $sheet->each((string) $a['parking'], $this->int($a, 'car_spaces'));

                break;
            case Tariff::Karaoke:
                $this->byCapacity('karaoke', $this->int($a, 'capacity'), $sheet);

                break;
            case Tariff::Stadiums:
                $this->byCapacity('stadium', $this->int($a, 'attendance'), $sheet);

                break;
            case Tariff::PaidLiveMusic:
                $this->byCapacity('paid_live', $this->int($a, 'capacity'), $sheet);

                break;
            case Tariff::MusicalShows:
                $this->byCapacity('musical_show', $this->int($a, 'capacity'), $sheet);

                break;
            case Tariff::LiveMusic:
                $this->byCapacity('live_music', $this->int($a, 'capacity'), $sheet);

                break;
            case Tariff::Concerts:
                $this->byCapacity('concert', $this->int($a, 'capacity'), $sheet);

                break;
            case Tariff::SportsBetting:
                $sheet->fixed((string) $a['betting']);

                break;
            case Tariff::MobileDjs:
                $sheet->each('dj', $this->int($a, 'djs'));

                break;
            case Tariff::CarWashes:
                $sheet->fixed((string) $a['car_wash']);

                break;
        }
    }

    private function byCapacity(string $rate, int $capacity, FeeSheet $sheet): void
    {
        $sheet->band($capacity, [$rate . '_60' => 60, $rate . '_40' => 40, $rate . '_under_40' => 0]);
    }

    /**
     * @param array<string, bool|int|string> $a
     */
    private function radio(array $a, FeeSheet $sheet): void
    {
        $station = (string) $a['station'];
        $coverage = (string) $a['coverage'];

        if (isset($a['airtime_revenue'])) {
            $sheet->percentOrFixed($station . '_' . $coverage . '_percent', $this->money($a, 'airtime_revenue'), $station . '_' . $coverage);

            return;
        }

        // Not every kind of station has a rate for every coverage: the nearest one applies.
        $sheet->fixed($station . '_' . match (true) {
            'radio_rural' === $station && in_array($coverage, ['nationwide', 'multiprovince'], true) => 'province',
            'radio_urban' !== $station && 'section' === $coverage => 'town',
            default => $coverage,
        });
    }

    /**
     * Checks every answer the tariff asks for, and drops the others.
     *
     * @param array<array-key, mixed> $answers
     *
     * @return array<string, bool|int|string> money as a string of minor units
     */
    private function normalise(LicenceType $type, array $answers): array
    {
        $clean = ['new_registration' => false];

        foreach ($type->getQuestions() as $question) {
            if (! $question->isAsked($clean)) {
                continue;
            }

            $answer = $answers[$question->key] ?? $question->default;
            $clean[$question->key] = match (true) {
                QuestionKind::Number === $question->kind && is_int($answer) && $answer >= $question->min && $answer <= $question->max => $answer,
                QuestionKind::YesNo === $question->kind && is_bool($answer) => $answer,
                QuestionKind::Choice === $question->kind && is_string($answer) && in_array($answer, $question->choices, true) => $answer,
                QuestionKind::Money === $question->kind && null !== $answer => $this->amount($type, $question, $answer),
                QuestionKind::Date === $question->kind && is_string($answer) && false !== DateTimeImmutable::createFromFormat('!Y-m-d', $answer) => $answer,
                default => throw $this->unanswered($type, $question),
            };
        }

        return $clean;
    }

    private function amount(LicenceType $type, Question $question, mixed $answer): string
    {
        if (! $answer instanceof BigNumber && ! is_int($answer) && ! is_string($answer)) {
            throw $this->unanswered($type, $question);
        }

        $amount = BigNumber::of($answer)->toScale(0, RoundingMode::HalfUp)->toBigInteger();

        return $amount->isLessThan($question->min) ? throw $this->unanswered($type, $question) : (string) $amount;
    }

    private function unanswered(LicenceType $type, Question $question): LicensingException
    {
        return LicensingException::because('Please answer "' . $this->translator->trans('licence.question.' . $question->key, ['%unit%' => $type->getUnitLabel()]) . '".');
    }

    /**
     * @param array<string, bool|int|string> $answers
     */
    private function int(array $answers, string $key): int
    {
        return (int) ($answers[$key] ?? 0);
    }

    /**
     * @param array<string, bool|int|string> $answers
     */
    private function money(array $answers, string $key): BigInteger
    {
        return BigInteger::of((string) ($answers[$key] ?? 0));
    }
}
