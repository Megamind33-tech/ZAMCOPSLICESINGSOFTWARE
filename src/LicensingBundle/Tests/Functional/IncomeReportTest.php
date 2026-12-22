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
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Test\Factory\ClientFactory;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\CompanyUser;
use SolidInvoice\CoreBundle\Entity\Discount;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\FinanceBundle\Entity\PaymentAllocation;
use SolidInvoice\FinanceBundle\Entity\PaymentVerification;
use SolidInvoice\FinanceBundle\Entity\Receipt;
use SolidInvoice\FinanceBundle\Entity\Reversal;
use SolidInvoice\FinanceBundle\Enum\ReceiptType;
use SolidInvoice\FinanceBundle\Enum\VerificationMethod;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Entity\Line;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\InvoiceBundle\Test\Factory\InvoiceFactory;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidInvoice\LicensingBundle\Report\IncomeReport;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Entity\PaymentMethod;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentFactory;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentMethodFactory;
use SolidInvoice\UserBundle\Test\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use function array_map;
use function array_values;
use function date_default_timezone_get;
use function date_default_timezone_set;
use function explode;
use function str_getcsv;
use function trim;

/**
 * The income of a month: what was invoiced, confirmed and reversed in it.
 */
#[Group('functional')]
final class IncomeReportTest extends WebTestCase
{
    use EnsureApplicationInstalled;

    private KernelBrowser $browser;

    private EntityManagerInterface $em;

    private Client $client;

    private PaymentMethod $bank;

    private LicenceType $hotel;

    private LicenceType $bus;

    private CompanyUser $membership;

    private int $count = 0;

    private string $timeZone;

    protected function setUp(): void
    {
        // As on the real server
        $this->timeZone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        self::ensureKernelShutdown();
        $_SERVER['SOLIDINVOICE_SINGLE_OFFICE'] = '1';
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $user = UserFactory::createOne(['totpSecret' => 'JBSWY3DPEHPK3PXP', 'companies' => [$this->company]]);
        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->client = ClientFactory::createOne(['company' => $this->company, 'currencyCode' => 'USD', 'name' => '=Mosi "Lodge"', 'archived' => null]);
        $this->bank = $this->method('Bank transfer', 'office_bank');
        $this->hotel = new LicenceType('HOTEL', 'Hotels', 'USD', BigInteger::of(100), BigInteger::zero(), 12);
        $this->bus = new LicenceType('BUS', 'Buses', 'USD', BigInteger::of(100), BigInteger::zero(), 12);
        $this->em->persist($this->hotel);
        $this->em->persist($this->bus);
        $this->em->flush();
        $this->membership = $this->em->getRepository(CompanyUser::class)->findOneBy(['user' => $user->getId()]) ?? throw new \LogicException();
        $this->role(StaffRole::GeneralManager);
        $this->browser->loginUser($user);
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timeZone);
        unset($_SERVER['SOLIDINVOICE_SINGLE_OFFICE'], $_ENV['SOLIDINVOICE_SINGLE_OFFICE']);
        parent::tearDown();
    }

    public function testEachAmountCountsInItsOwnMonth(): void
    {
        $invoice = $this->invoice(25000, '2026-03-31', $this->hotel);
        $this->invoice(4000, '2026-04-01');
        $this->invoice(9900, '2026-03-10', status: InvoiceStatus::Draft);
        $this->invoice(9900, '2026-03-10', status: InvoiceStatus::Cancelled);
        $this->invoice(9900, '2026-03-10', status: InvoiceStatus::Archived);

        // Confirmed at 23:59 and at midnight in Lusaka, which is two hours ahead of the server.
        $payment = $this->payment(20000, '2026-03-31 21:59:59', $invoice);
        $this->payment(5000, '2026-03-31 22:00:00', $invoice);
        $this->payment(700, '2026-02-28 22:00:00');
        $this->payment(300, '2026-02-28 21:59:59');
        // The money of a credit payment counted when it came in.
        $this->payment(1111, '2026-03-15 10:00:00', $invoice, $this->method('Credit', 'credit'));
        $this->reversal($payment, 20000, '2026-04-02 08:00:00');

        $months = self::getContainer()->get(IncomeReport::class)->year(2026)['months'];

        self::assertSame(['invoiced' => '25000', 'received' => '20700', 'reversed' => '0', 'income' => '20700'], $this->plain($months[3]['totals']['USD']));
        self::assertSame(['invoiced' => '4000', 'received' => '5000', 'reversed' => '20000', 'income' => '-15000'], $this->plain($months[4]['totals']['USD']));
        self::assertSame(['invoiced' => '0', 'received' => '300', 'reversed' => '0', 'income' => '300'], $this->plain($months[2]['totals']['USD']));
        self::assertSame(['invoiced' => '29000', 'received' => '26000', 'reversed' => '20000', 'income' => '6000'], $this->plain(self::getContainer()->get(IncomeReport::class)->year(2026)['totals']['USD']));
        self::assertSame('2026-04-01', $months[4]['payments'][0]['date']->format('Y-m-d'));
        self::assertSame('0', (string) self::getContainer()->get(IncomeReport::class)->year(2025)['totals']['USD']['income']);
    }

    public function testAPaymentForSeveralInvoicesIsSplitByLicenceType(): void
    {
        $payment = $this->payment(30000, '2026-03-05 10:00:00');
        $allocations = [];

        foreach ([[$this->hotel, 15000], [$this->bus, 9000], [null, 1000]] as [$type, $amount]) {
            $this->em->persist($allocations[] = new PaymentAllocation($payment, $this->invoice($amount, '2026-02-01', $type), BigInteger::of($amount), 'USD', 'a' . $amount, 'x', 'Test', new DateTimeImmutable('2026-03-06')));
        }

        // Two receipts for one payment must not count it twice.
        foreach ([1, 2] as $number) {
            $this->em->persist(new Receipt('ZAM-RCT-' . $number, ReceiptType::Full, $payment, BigInteger::of(30000), BigInteger::of($number), 'USD', 'x', 'Test', new DateTimeImmutable('2026-03-06')));
        }

        $this->em->flush();
        $this->reversal($payment, 9000, '2026-03-20 10:00:00', $allocations[1]);
        $this->reversal($payment, 5000, '2026-03-21 10:00:00');

        $month = self::getContainer()->get(IncomeReport::class)->year(2026)['months'][3];

        self::assertSame(
            ['Buses' => ['9000', '9000'], 'Hotels' => ['15000', '0'], 'other' => ['1000', '0'], 'unused' => ['5000', '5000']],
            array_map(static fn (array $sums): array => [(string) $sums['received'], (string) $sums['reversed']], $month['types']['USD']),
        );
        self::assertSame('16000', (string) $month['methods']['USD']['Bank transfer']['income']);
        self::assertCount(1, $month['payments']);
        self::assertSame('ZAM-RCT-1, ZAM-RCT-2', $month['payments'][0]['number']);
    }

    public function testThePageAndTheFilesShowTheMonth(): void
    {
        $invoice = $this->invoice(25000, '2026-03-02', $this->hotel);
        $this->payment(25000, '2026-03-05 10:00:00', $invoice);
        PaymentFactory::createOne(['company' => $this->company, 'client' => $this->client, 'method' => $this->bank, 'totalAmount' => 100, 'currencyCode' => 'USD', 'status' => PaymentStatus::Captured, 'completed' => new DateTimeImmutable('2026-03-09')]);
        // What happened stays in the report when the client is put away.
        $this->client->archive();
        $this->em->flush();

        $this->browser->request('GET', '/licensing/income?month=2026-03');
        self::assertResponseRedirects('/licensing/income/2026-03');
        $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'March 2026');
        self::assertSelectorTextContains('body', 'not in the report: 1.');

        foreach (['Hotels', 'Bank transfer', '$250.00', '=Mosi "Lodge"', '05 Mar 2026'] as $text) {
            self::assertSelectorTextContains('.page-body', $text);
        }

        $this->browser->request('GET', '/licensing/income/2026-03.csv');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('zamcops-income-2026-03.csv', (string) $this->browser->getResponse()->headers->get('Content-Disposition'));
        $lines = array_map(static fn (string $line): array => str_getcsv($line, escape: ''), explode("\r\n", trim((string) $this->browser->getResponse()->getContent())));
        self::assertCount(3, $lines);
        self::assertSame(['2026-03-02', 'Invoice', $invoice->getInvoiceId(), "'=Mosi \"Lodge\"", 'Hotels', '', '', 'USD', '250.00', '', ''], $lines[1]);
        self::assertSame(['Bank transfer', '250.00'], [$lines[2][5], $lines[2][9]]);

        $this->browser->request('GET', '/licensing/income/2026-03.pdf');
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('%PDF', (string) $this->browser->getResponse()->getContent());

        // Nothing has happened in a month that is still to come.
        $this->browser->request('GET', '/licensing/income/2099-01');
        self::assertResponseRedirects('/licensing/income');
        $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        $this->browser->request('GET', '/licensing/income/2026-13');
        self::assertResponseStatusCodeSame(404);
    }

    public function testOnlySomeRolesSeeIt(): void
    {
        $allowed = [StaffRole::Administrator, StaffRole::GeneralManager, StaffRole::ChiefLicensingOfficer, StaffRole::Finance];

        foreach (StaffRole::cases() as $role) {
            $this->role($role);
            $may = \in_array($role, $allowed, true);

            foreach (['', '/2026-03', '/2026-03.csv', '/2026-03.pdf'] as $page) {
                $this->browser->request('GET', '/licensing/income' . $page);
                self::assertResponseStatusCodeSame($may ? 200 : 403, $role->value . $page);
            }

            $this->browser->request('GET', '/licensing/applications');
            self::assertSelectorCount($may ? 1 : 0, 'a[href$="/licensing/income"]', $role->value);

            // The office's totals are not to be read off another page either.
            foreach (['/dashboard' => ['Total Revenue', 'Outstanding', 'Revenue Trend'], '/invoices/' => ['Total Income', 'Outstanding'], '/payments/' => ['Total Received', 'This Month'], '/clients/' => ['Outstanding Balance']] as $page => $labels) {
                $this->browser->request('GET', $page);
                self::assertResponseIsSuccessful();

                // The list of clients has a column with this name.
                $part = '/clients/' === $page ? '.row-cards' : '.page-body';

                foreach ($labels as $label) {
                    $may ? self::assertSelectorTextContains($part, $label) : self::assertSelectorTextNotContains($part, $label, $role->value . $page);
                }
            }
        }

        $this->role();
        $this->browser->request('GET', '/licensing/income');
        self::assertResponseStatusCodeSame(403);
    }

    private function role(StaffRole ...$roles): void
    {
        $membership = $this->em->find(CompanyUser::class, $this->membership->getId());
        self::assertInstanceOf(CompanyUser::class, $membership);
        $membership->setStaffRoles(array_values($roles));
        $this->em->flush();
    }

    private function method(string $name, string $gateway): PaymentMethod
    {
        return PaymentMethodFactory::createOne(['company' => $this->company, 'name' => $name, 'gatewayName' => $gateway, 'factoryName' => 'offline', 'internal' => true, 'enabled' => true]);
    }

    private function invoice(int $total, string $date, ?LicenceType $type = null, InvoiceStatus $status = InvoiceStatus::Pending): Invoice
    {
        $invoice = InvoiceFactory::new(['company' => $this->company, 'status' => $status, 'client' => $this->client, 'invoiceDate' => new DateTimeImmutable($date), 'paidDate' => null, 'discount' => new Discount(), 'archived' => null])
            ->afterInstantiate(static function (Invoice $invoice) use ($total): void {
                $invoice->addLine(new Line()->setDescription('Licence fee')->setQty(1)->setPrice($total));
            })
            ->create();
        $invoice->setBalance($invoice->getTotal());

        if ($type instanceof LicenceType) {
            $application = new LicenceApplication('APP-' . ++$this->count, $this->client, $type, 1);
            new \ReflectionProperty($application, 'invoice')->setValue($application, $invoice);
            $this->em->persist($application);
        }

        $this->em->flush();

        return $invoice;
    }

    private function payment(int $amount, string $confirmed, ?Invoice $invoice = null, ?PaymentMethod $method = null): Payment
    {
        $payment = PaymentFactory::createOne([...($invoice instanceof Invoice ? ['invoice' => $invoice] : []), 'company' => $this->company, 'client' => $this->client, 'method' => $method ?? $this->bank, 'totalAmount' => $amount, 'currencyCode' => 'USD', 'status' => PaymentStatus::Captured, 'completed' => new DateTimeImmutable('2026-01-01')]);
        $this->em->persist(new PaymentVerification($payment, VerificationMethod::BankStatement, 'STMT', 'x', 'Test', new DateTimeImmutable($confirmed)));
        $this->em->flush();

        return $payment;
    }

    private function reversal(Payment $payment, int $amount, string $at, ?PaymentAllocation $allocation = null): void
    {
        ++$this->count;
        $this->em->persist(new Reversal('ZAM-REV-' . $this->count, $payment, $allocation, BigInteger::of($amount), 'USD', 'The cheque bounced', 'r' . $this->count, 'x', 'Test', 'y', 'Other', new DateTimeImmutable($at)));
        $this->em->flush();
    }

    /**
     * @param array<string, BigInteger> $sums
     *
     * @return array<string, string>
     */
    private function plain(array $sums): array
    {
        return array_map(strval(...), $sums);
    }
}
