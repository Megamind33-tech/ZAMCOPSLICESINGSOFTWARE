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

namespace SolidInvoice\LicensingBundle\Tests\Functional;

use Brick\Math\BigInteger;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use SolidInvoice\ClientBundle\Test\Factory\ClientFactory;
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\LicensingBundle\Entity\Licence;
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidInvoice\LicensingBundle\Exception\LicensingException;
use SolidInvoice\LicensingBundle\Service\LicensingWorkflow;
use SolidInvoice\LicensingBundle\Service\TariffInstaller;
use SolidInvoice\LicensingBundle\Tariff\Tariff;
use SolidInvoice\LicensingBundle\Tariff\TariffCalculator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;
use function abs;
use function array_column;
use function array_keys;
use function array_unique;
use function file_get_contents;
use function json_decode;
use function json_encode;
use function round;
use function str_starts_with;
use function strtolower;

#[Group('functional')]
final class TariffTest extends KernelTestCase
{
    use EnsureApplicationInstalled;

    private const array SEATS_90 = ['restaurant' => 'restaurant_2', 'seats' => 90, 'music_started' => false];

    /**
     * Answers and the fees that the previous ZAMCOPS system worked out for them, eight for every tariff.
     */
    public function testFeesAreThoseOfThePreviousSystem(): void
    {
        /** @var list<array{string, int, array<string, mixed>, float|int}> $cases */
        $cases = json_decode((string) file_get_contents(__DIR__ . '/../Fixtures/old_calculator.json'), true, 512, JSON_THROW_ON_ERROR);

        foreach ($cases as [$code, $index, $answers, $expected]) {
            $type = LicenceType::forTariff(Tariff::from($code), 'ZMW');
            $type->setPriceIndex($index);
            $case = $code . ' ' . json_encode($answers, JSON_THROW_ON_ERROR);

            if (0 === $expected) {
                // A lodge without bar and restaurant. The owner has since decided that its rooms count.
                self::assertSame('HL', $code, $case);

                continue;
            }

            $fee = $this->calculator()->calculate($type, $answers);

            // The old system counted in floating point, so it can be a ngwee off.
            self::assertLessThanOrEqual(2, abs($fee->total->toInt() - (int) round($expected * 100)), $case);
            self::assertTrue(BigInteger::sum(...array_column($fee->lines, 'amount'))->isEqualTo($fee->total), $case);
        }

        self::assertCount(27, array_unique(array_column($cases, 0)));
    }

    public function testEveryQuestionChoiceAndRateHasALabel(): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $keys = [];

        foreach (Tariff::cases() as $tariff) {
            $keys[] = 'licence.basis.' . strtolower($tariff->value);

            foreach ($tariff->getQuestions() as $question) {
                $keys[] = 'licence.question.' . $question->key;

                foreach ($question->choices as $choice) {
                    $keys[] = 'licence.choice.' . $choice;
                }
            }

            foreach (array_keys($tariff->getDefaultRates()) as $rate) {
                $keys[] = 'licence.rate.' . $rate;
            }
        }

        foreach (array_unique($keys) as $key) {
            self::assertFalse(str_starts_with($translator->trans($key), 'licence.'), $key);
        }
    }

    public function testTheFeeIsExplainedAndDoublesForMusicUsedWithoutALicence(): void
    {
        $type = LicenceType::forTariff(Tariff::Restaurants, 'ZMW');
        $type->setPriceIndex(10_400);
        $fee = $this->calculator()->calculate($type, ['music_started' => true, 'new_registration' => false] + self::SEATS_90);

        // 50 × 15 + 25 × 13 + 15 × 12 = 1,255.00, plus 4%, times two.
        self::assertSame('261040', (string) $fee->total);
        self::assertSame(90, $fee->units);
        self::assertSame(['75000', '32500', '18000', '5020', '130520'], array_column($fee->lines, 'amount'));
        self::assertSame('Price index', $fee->lines[3]['label']);

        // A new client who had already started pays the normal fee.
        $new = $this->calculator()->calculate($type, ['music_started' => true, 'new_registration' => true] + self::SEATS_90);
        self::assertSame('130520', (string) $new->total);
    }

    public function testAnUnansweredQuestionIsNeverGuessed(): void
    {
        $this->expectException(LicensingException::class);
        $this->expectExceptionMessage('Please answer "Number of seats"');
        $this->calculator()->calculate(LicenceType::forTariff(Tariff::Restaurants, 'ZMW'), ['restaurant' => 'restaurant_1', 'music_started' => false]);
    }

    public function testALodgeWithoutBarAndRestaurantPaysByItsRooms(): void
    {
        $type = LicenceType::forTariff(Tariff::Hotels, 'ZMW');
        $type->setRates(['lodge_rooms_to_50' => 90_000, 'lodge_rooms_51' => 110_000, 'lodge_rooms_101' => 130_000, 'lodge_rooms_151' => 150_000, 'lodge_rooms_over_200' => 170_000]);
        $lodge = ['establishment' => 'lodge', 'has_bar' => false, 'has_restaurant' => false, 'music_started' => false];

        foreach ([1 => '90000', 50 => '90000', 51 => '110000', 101 => '130000', 151 => '150000', 201 => '170000'] as $rooms => $fee) {
            self::assertSame($fee, (string) $this->calculator()->calculate($type, $lodge + ['rooms' => $rooms])->total);
        }

        // With a bar the rooms are not asked for, and do not count.
        self::assertSame('150000', (string) $this->calculator()->calculate($type, ['has_bar' => true, 'rooms' => 300] + $lodge)->total);

        $this->expectExceptionMessage('Please answer "Number of rooms"');
        $this->calculator()->calculate($type, $lodge);
    }

    public function testTheDiscountIsFivePercentOffTheWholeFee(): void
    {
        $type = LicenceType::forTariff(Tariff::Restaurants, 'ZMW');
        $fee = $this->calculator()->calculate($type, ['music_started' => true, 'new_registration' => false, 'discount' => true] + self::SEATS_90);

        // 1,255.00 times two, less 125.50.
        self::assertSame('238450', (string) $fee->total);
        self::assertSame(['label' => 'Discount', 'detail' => '5%', 'amount' => '-12550'], $fee->lines[4]);

        // Only when it is given
        self::assertFalse($this->calculator()->calculate($type, self::SEATS_90)->answers['discount']);
    }

    public function testOnlyTheLodgeRoomsAreUndecided(): void
    {
        foreach (Tariff::cases() as $tariff) {
            self::assertSame(Tariff::Hotels === $tariff, LicenceType::forTariff($tariff, 'ZMW')->hasUnsetRate(), $tariff->value);
        }
    }

    public function testATariffWithoutAFeeIsRefused(): void
    {
        $type = LicenceType::forTariff(Tariff::JukeBoxes, 'ZMW');
        $type->setRates(['machine' => 0]);

        $this->expectExceptionMessage('no fee for these answers');
        $this->calculator()->calculate($type, ['machines' => 2, 'music_started' => false]);
    }

    public function testAnAddedTariffCanOnlyBeFreeWhenItNeedNotBePaidFor(): void
    {
        $free = new LicenceType('SCH', 'Schools', 'ZMW', BigInteger::zero(), BigInteger::zero(), 12, 'school', false);
        self::assertSame('0', (string) $this->calculator()->calculate($free, ['units' => 1, 'music_started' => false])->total);

        $undecided = new LicenceType('FAIR', 'Fairs', 'ZMW', BigInteger::zero(), BigInteger::zero(), 12, 'stall');
        $this->expectExceptionMessage('no fee for these answers');
        $this->calculator()->calculate($undecided, ['units' => 1, 'music_started' => false]);
    }

    public function testInstallingTheTariffsAgainKeepsChangedRates(): void
    {
        $installer = self::getContainer()->get(TariffInstaller::class);
        // As in the installation, where the office is no longer managed by then.
        $this->em()->clear();
        self::assertSame(27, $installer->install($this->company));

        $type = $this->type(Tariff::JukeBoxes);
        $type->setRates(['machine' => 70_000]);
        $this->em()->flush();

        self::assertSame(0, $installer->install($this->company));
        $this->em()->clear();
        self::assertSame(['machine' => 70_000], $this->type(Tariff::JukeBoxes)->getRates());
    }

    public function testLicencesLastAsLongAsWasPaidFor(): void
    {
        $quarter = $this->issue(Tariff::PublicTransport, ['vehicle' => 'taxi', 'vehicles' => 2, 'billing' => 'quarterly', 'music_started' => false]);
        self::assertSame($quarter->getValidFrom()->modify('+3 months -1 day')->format('Y-m-d'), $quarter->getValidUntil()->format('Y-m-d'));
        self::assertSame(2, $quarter->getUnits());

        $show = $this->issue(Tariff::Exhibitions, ['first_day' => '2027-07-29', 'days' => 5, 'music_started' => false]);
        self::assertSame('2027-07-29', $show->getValidFrom()->format('Y-m-d'));
        self::assertSame('2027-08-02', $show->getValidUntil()->format('Y-m-d'));

        $year = $this->issue(Tariff::Salons, ['salon' => 'salon_a', 'music_started' => false]);
        self::assertSame(new DateTimeImmutable('today')->modify('+12 months -1 day')->format('Y-m-d'), $year->getValidUntil()->format('Y-m-d'));
    }

    public function testTheInvoiceIsForTheTariffFeeAndSaysHowItWasReached(): void
    {
        $licence = $this->issue(Tariff::Restaurants, self::SEATS_90);
        $invoice = $licence->getApplication()->getInvoice();
        self::assertNotNull($invoice);
        self::assertSame('125500', (string) $invoice->getTotal());

        $line = $invoice->getLines()->first();
        self::assertNotFalse($line);
        self::assertStringContainsString('Standard restaurant: seats 51 to 75, each (25 × ', (string) $line->getDescription());
    }

    /**
     * @param array<string, mixed> $answers
     */
    private function issue(Tariff $tariff, array $answers): Licence
    {
        self::getContainer()->get(TariffInstaller::class)->install($this->company);
        $type = $this->type($tariff);
        $type->describe($type->getName(), $type->getUnitLabel(), 12, false);
        $flow = self::getContainer()->get(LicensingWorkflow::class);
        $clerk = new Actor('u-clerk', 'Clerk');
        $client = ClientFactory::createOne(['company' => $this->company, 'currencyCode' => 'ZMW', 'archived' => null]);

        $application = $flow->apply($client, $type, $answers, $clerk);
        $flow->submit($application, $clerk);
        $flow->assess($application, $answers, true, 'Visited', $clerk);
        $flow->invoice($application, $clerk);
        $flow->decide($application, true, 'Fine', new Actor('u-approver', 'Approver'));

        return $flow->issue($application, $clerk);
    }

    private function type(Tariff $tariff): LicenceType
    {
        $type = $this->em()->getRepository(LicenceType::class)->findOneBy(['tariff' => $tariff]);
        self::assertInstanceOf(LicenceType::class, $type);

        return $type;
    }

    private function calculator(): TariffCalculator
    {
        return self::getContainer()->get(TariffCalculator::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
