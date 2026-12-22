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

use function str_ends_with;

/**
 * The ZAMCOPS tariffs: what each one asks, and the rates it starts with. Rates are copied to the
 * licence type when it is created and are changed there, by the Chief Licensing Officer. How the answers and
 * rates make a fee is in {@see TariffCalculator}.
 */
enum Tariff: string
{
    case Shops = 'PS';
    case ShoppingCentres = 'SC';
    case Nightclubs = 'DN';
    case Restaurants = 'RT';
    case Events = 'WS';
    case Bars = 'BT';
    case Casinos = 'CG';
    case JukeBoxes = 'JB';
    case OpenPlaces = 'OP';
    case Exhibitions = 'EA';
    case Hotels = 'HL';
    case Radio = 'S1';
    case Television = 'S2';
    case PublicTransport = 'PT';
    case Salons = 'HB';
    case Aircraft = 'AC';
    case Ringtones = 'RS';
    case Roadhouses = 'CT';
    case Karaoke = 'KD';
    case Stadiums = 'SR';
    case PaidLiveMusic = 'LP';
    case MusicalShows = 'MH';
    case LiveMusic = 'LM';
    case Concerts = 'LC';
    case SportsBetting = 'SB';
    case MobileDjs = 'MOBILE_DJ';
    case CarWashes = 'CAR_WASH';

    public function getName(): string
    {
        return match ($this) {
            self::Shops => 'Shops, Stores, Offices, Banks',
            self::ShoppingCentres => 'Shopping Centres',
            self::Nightclubs => 'Discos, Nightclubs, Mobile DJs',
            self::Restaurants => 'Restaurants, Cafes, Snack Bars',
            self::Events => 'Weddings, Conferences, Events',
            self::Bars => 'Bars and Taverns',
            self::Casinos => 'Casino and Gaming',
            self::JukeBoxes => 'Juke Boxes',
            self::OpenPlaces => 'Open Places (Service and Bus Stations)',
            self::Exhibitions => 'Exhibition Stands (Trade Fair, Agricultural Show)',
            self::Hotels => 'Hotels, Motels, Lodges',
            self::Radio => 'Radio Broadcasting',
            self::Television => 'Television Broadcasting',
            self::PublicTransport => 'Public Transport',
            self::Salons => 'Salons, Barbershops, Gyms',
            self::Aircraft => 'Aircraft',
            self::Ringtones => 'Ringtone Service Providers',
            self::Roadhouses => 'Roadhouses, Takeaways',
            self::Karaoke => 'Karaoke, Dancing Shows',
            self::Stadiums => 'Sports Stadiums, Race Tracks',
            self::PaidLiveMusic => 'Paid Live Music Performances',
            self::MusicalShows => 'Musical Shows in Halls',
            self::LiveMusic => 'Live Music (Occasional)',
            self::Concerts => 'Light Music Concerts',
            self::SportsBetting => 'Sports Betting',
            self::MobileDjs => 'Mobile DJ Subscription',
            self::CarWashes => 'Car Wash with Mini Pub',
        };
    }

    /**
     * What the licence counts, as in "40 × seat".
     */
    public function getUnitLabel(): string
    {
        return match ($this) {
            self::ShoppingCentres, self::OpenPlaces => 'speaker',
            self::Restaurants => 'seat',
            self::Events => 'person',
            self::JukeBoxes => 'machine',
            self::Exhibitions => 'day',
            self::Radio, self::Television => 'station',
            self::PublicTransport => 'vehicle',
            self::Aircraft => 'aircraft',
            self::Ringtones => 'service',
            self::MobileDjs => 'DJ',
            default => 'venue',
        };
    }

    /**
     * The question whose answer is the number of units, or null when the licence covers one of them.
     */
    public function getUnitsQuestion(): ?string
    {
        return match ($this) {
            self::ShoppingCentres, self::OpenPlaces => 'speakers',
            self::Restaurants => 'seats',
            self::Events => 'capacity',
            self::JukeBoxes => 'machines',
            self::Exhibitions => 'days',
            self::PublicTransport => 'vehicles',
            self::Aircraft => 'aircraft',
            self::MobileDjs => 'djs',
            default => null,
        };
    }

    /**
     * @return list<Question>
     */
    public function getQuestions(): array
    {
        return [
            ...match ($this) {
                self::Shops => [
                    new Question('area'),
                    new Question('employees', min: 0),
                    new Question('hours_per_day', max: 24),
                    new Question('days_per_year', max: 366),
                    new Question('chain_store', QuestionKind::YesNo),
                ],
                self::ShoppingCentres => [
                    new Question('speakers'),
                ],
                self::Nightclubs => [
                    new Question('disco', QuestionKind::Choice, ['disco_fixed', 'disco_mobile']),
                    new Question('capacity', when: ['disco' => ['disco_fixed']]),
                    new Question('gross_revenue', QuestionKind::Money, min: 0),
                ],
                self::Restaurants => [
                    new Question('restaurant', QuestionKind::Choice, ['restaurant_1', 'restaurant_2']),
                    new Question('seats'),
                ],
                self::Events => [
                    new Question('capacity'),
                ],
                self::Bars => [
                    new Question('bar', QuestionKind::Choice, ['bar_1', 'bar_2']),
                    new Question('capacity'),
                ],
                self::Casinos => [
                    new Question('casino', QuestionKind::Choice, ['casino_a', 'casino_b']),
                    new Question('capacity'),
                ],
                self::JukeBoxes => [
                    new Question('machines'),
                ],
                self::OpenPlaces => [
                    new Question('speakers'),
                ],
                self::Exhibitions => [
                    new Question('first_day', QuestionKind::Date),
                    new Question('days', max: 366),
                ],
                self::Hotels => [
                    new Question('establishment', QuestionKind::Choice, ['hotel', 'motel', 'lodge', 'guest_house']),
                    new Question('has_bar', QuestionKind::YesNo, when: ['establishment' => ['motel', 'lodge', 'guest_house']]),
                    new Question('has_restaurant', QuestionKind::YesNo, when: ['establishment' => ['motel', 'lodge', 'guest_house']]),
                    // Without a bar and a restaurant the rooms decide, as in a hotel
                    new Question('rooms', when: ['establishment' => ['hotel']], orWhen: ['establishment' => ['motel', 'lodge', 'guest_house'], 'has_bar' => ['0'], 'has_restaurant' => ['0']]),
                ],
                self::Radio => [
                    new Question('station', QuestionKind::Choice, ['radio_urban', 'radio_rural', 'radio_community']),
                    new Question('coverage', QuestionKind::Choice, ['nationwide', 'multiprovince', 'province', 'town', 'section']),
                    new Question('airtime_revenue', QuestionKind::Money, when: ['station' => ['radio_urban'], 'coverage' => ['nationwide', 'multiprovince']], min: 0),
                ],
                self::Television => [
                    new Question('tv_station', QuestionKind::Choice, ['tv_commercial', 'tv_community']),
                    new Question('airtime_revenue', QuestionKind::Money, min: 0),
                ],
                self::PublicTransport => [
                    new Question('vehicle', QuestionKind::Choice, ['coach_large', 'coach_small', 'minibus_large', 'minibus_small', 'taxi', 'train']),
                    new Question('vehicles'),
                    new Question('billing', QuestionKind::Choice, ['annual', 'quarterly']),
                ],
                self::Salons => [
                    new Question('salon', QuestionKind::Choice, ['salon_a', 'salon_b', 'salon_c']),
                ],
                self::Aircraft => [
                    new Question('flight', QuestionKind::Choice, ['international_large', 'international_small', 'domestic_large', 'domestic_small']),
                    new Question('aircraft'),
                ],
                self::Ringtones => [
                    new Question('gross_receipts', QuestionKind::Money),
                ],
                self::Roadhouses => [
                    new Question('parking', QuestionKind::Choice, ['parking_1', 'parking_2', 'parking_3']),
                    new Question('car_spaces', when: ['parking' => ['parking_1', 'parking_2']]),
                ],
                self::Karaoke => [
                    new Question('capacity'),
                ],
                self::Stadiums => [
                    new Question('attendance'),
                ],
                self::PaidLiveMusic => [
                    new Question('capacity'),
                ],
                self::MusicalShows => [
                    new Question('capacity'),
                ],
                self::LiveMusic => [
                    new Question('capacity'),
                ],
                self::Concerts => [
                    new Question('capacity'),
                ],
                self::SportsBetting => [
                    new Question('betting', QuestionKind::Choice, ['betting_a', 'betting_b', 'betting_c']),
                ],
                self::MobileDjs => [
                    new Question('djs'),
                ],
                self::CarWashes => [
                    new Question('car_wash', QuestionKind::Choice, ['car_wash_a', 'car_wash_b']),
                ],
            },
            ...self::getCommonQuestions(),
        ];
    }

    /**
     * Asked for every licence, also for the tariffs the Chief Licensing Officer adds.
     *
     * @return list<Question>
     */
    public static function getCommonQuestions(): array
    {
        return [
            new Question('music_started', QuestionKind::YesNo),
            // A new client is not charged double for having started before registering.
            new Question('new_registration', QuestionKind::YesNo, when: ['music_started' => ['1']]),
            new Question('discount', QuestionKind::YesNo, default: false),
        ];
    }

    /**
     * Money in ngwee, percentages in hundredths of a percent (1.5% is 150).
     *
     * @return array<string, int>
     */
    public function getDefaultRates(): array
    {
        return match ($this) {
            self::Shops => [
                'area_to_200' => 2_500,
                'area_to_400' => 1_500,
                'area_over_400' => 1_500,
                'employees' => 100,
                'shop_minimum' => 100_000,
                'chain_minimum' => 150_000,
            ],
            self::ShoppingCentres => [
                'centre_speaker' => 15_000,
            ],
            self::Nightclubs => [
                'disco_50' => 300_000,
                'disco_30' => 250_000,
                'disco_under_30' => 200_000,
                'disco_mobile' => 150_000,
                'revenue_percent' => 150,
            ],
            self::Restaurants => [
                'restaurant_1_seats_50' => 2_500,
                'restaurant_1_seats_75' => 1_800,
                'restaurant_1_seats_100' => 1_600,
                'restaurant_1_seats_more' => 1_100,
                'restaurant_1_minimum' => 150_000,
                'restaurant_2_seats_50' => 1_500,
                'restaurant_2_seats_75' => 1_300,
                'restaurant_2_seats_100' => 1_200,
                'restaurant_2_seats_more' => 600,
                'restaurant_2_minimum' => 100_000,
            ],
            self::Events => [
                'people_50' => 2_500,
                'people_75' => 1_800,
                'people_100' => 1_500,
                'people_more' => 1_000,
            ],
            self::Bars => [
                'bar_1_60' => 200_000,
                'bar_1_40' => 150_000,
                'bar_1_15' => 150_000,
                'bar_1_under_15' => 100_000,
                'bar_2_60' => 50_000,
                'bar_2_40' => 30_000,
                'bar_2_15' => 25_000,
                'bar_2_under_15' => 15_000,
            ],
            self::Casinos => [
                'casino_a_60' => 450_000,
                'casino_a_under_60' => 350_000,
                'casino_b_60' => 250_000,
                'casino_b_under_60' => 150_000,
            ],
            self::JukeBoxes => [
                'machine' => 60_000,
            ],
            self::OpenPlaces => [
                'open_place_speaker' => 150_000,
            ],
            self::Exhibitions => [
                'exhibition_day' => 75_000,
            ],
            self::Hotels => [
                'hotel_over_200' => 1_500_000,
                'hotel_151' => 1_000_000,
                'hotel_101' => 800_000,
                'hotel_51' => 450_000,
                'hotel_to_50' => 360_000,
                'lodge_bar_and_restaurant' => 200_000,
                'lodge_bar_or_restaurant' => 150_000,
                // Not known. Refused until the Chief Licensing Officer sets them.
                'lodge_rooms_to_50' => 0,
                'lodge_rooms_51' => 0,
                'lodge_rooms_101' => 0,
                'lodge_rooms_151' => 0,
                'lodge_rooms_over_200' => 0,
            ],
            self::Radio => [
                'radio_urban_nationwide' => 6_000_000,
                'radio_urban_nationwide_percent' => 300,
                'radio_urban_multiprovince' => 2_000_000,
                'radio_urban_multiprovince_percent' => 150,
                'radio_urban_province' => 1_000_000,
                'radio_urban_town' => 800_000,
                'radio_urban_section' => 500_000,
                'radio_rural_province' => 700_000,
                'radio_rural_town' => 400_000,
                'radio_community_nationwide' => 850_000,
                'radio_community_multiprovince' => 650_000,
                'radio_community_province' => 450_000,
                'radio_community_town' => 350_000,
            ],
            self::Television => [
                'tv_commercial' => 2_000_000,
                'tv_commercial_percent' => 300,
                'tv_community' => 1_000_000,
                'tv_community_percent' => 150,
            ],
            self::PublicTransport => [
                'annual_coach_large' => 58_000,
                'annual_coach_small' => 48_000,
                'annual_minibus_large' => 15_000,
                'annual_minibus_small' => 13_500,
                'annual_taxi' => 13_500,
                'annual_train' => 130_000,
                'quarterly_coach_large' => 17_500,
                'quarterly_coach_small' => 14_500,
                'quarterly_minibus_large' => 6_500,
                'quarterly_minibus_small' => 4_500,
                'quarterly_taxi' => 3_800,
                'quarterly_train' => 38_000,
            ],
            self::Salons => [
                'salon_a' => 100_000,
                'salon_b' => 50_000,
                'salon_c' => 30_000,
            ],
            self::Aircraft => [
                'international_large' => 650_000,
                'international_small' => 450_000,
                'domestic_large' => 350_000,
                'domestic_small' => 250_000,
            ],
            self::Ringtones => [
                'performance_percent' => 800,
                'mechanical_percent' => 700,
            ],
            self::Roadhouses => [
                'parking_1' => 2_000,
                'parking_2' => 1_700,
                'parking_3' => 80_000,
            ],
            self::Karaoke => [
                'karaoke_60' => 300_000,
                'karaoke_40' => 200_000,
                'karaoke_under_40' => 150_000,
            ],
            self::Stadiums => [
                'stadium_60' => 500_000,
                'stadium_40' => 350_000,
                'stadium_under_40' => 200_000,
            ],
            self::PaidLiveMusic => [
                'paid_live_60' => 400_000,
                'paid_live_40' => 200_000,
                'paid_live_under_40' => 100_000,
            ],
            self::MusicalShows => [
                'musical_show_60' => 500_000,
                'musical_show_40' => 350_000,
                'musical_show_under_40' => 200_000,
            ],
            self::LiveMusic => [
                'live_music_60' => 500_000,
                'live_music_40' => 350_000,
                'live_music_under_40' => 150_000,
            ],
            self::Concerts => [
                'concert_60' => 600_000,
                'concert_40' => 450_000,
                'concert_under_40' => 300_000,
            ],
            self::SportsBetting => [
                'betting_a' => 250_000,
                'betting_b' => 150_000,
                'betting_c' => 100_000,
            ],
            self::MobileDjs => [
                'dj' => 150_000,
            ],
            self::CarWashes => [
                'car_wash_a' => 100_000,
                'car_wash_b' => 50_000,
            ],
        };
    }

    public static function isPercentage(string $rate): bool
    {
        return str_ends_with($rate, '_percent');
    }
}
