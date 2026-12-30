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
use ReflectionProperty;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Test\Factory\ClientFactory;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\CompanyUser;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\CoreBundle\Test\Factory\CompanyFactory;
use SolidInvoice\FinanceBundle\Entity\AuditEvent;
use SolidInvoice\FinanceBundle\Service\InvoiceSettlement;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\LicensingBundle\Entity\IssuedDocument;
use SolidInvoice\LicensingBundle\Entity\Licence;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidInvoice\LicensingBundle\Enum\ApplicationStatus;
use SolidInvoice\LicensingBundle\Enum\LicenceStatus;
use SolidInvoice\LicensingBundle\Tariff\Tariff;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentFactory;
use SolidInvoice\UserBundle\Entity\User;
use SolidInvoice\UserBundle\Test\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use function array_column;
use function array_values;
use function method_exists;
use function trim;

#[Group('functional')]
final class StaffScreensTest extends WebTestCase
{
    use EnsureApplicationInstalled;

    private KernelBrowser $browser;

    private EntityManagerInterface $em;

    private User $clerk;

    private User $approver;

    private Client $client;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->clerk = UserFactory::createOne(['companies' => [$this->company], 'firstName' => 'Chanda', 'lastName' => 'Mwale']);
        $this->approver = UserFactory::createOne(['companies' => [$this->company], 'firstName' => 'Bwalya', 'lastName' => 'Phiri']);
        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->client = ClientFactory::createOne(['company' => $this->company, 'currencyCode' => 'USD', 'name' => 'Mosi Lodge', 'archived' => null]);
        $this->give($this->clerk, StaffRole::Administrator, StaffRole::ChiefLicensingOfficer, StaffRole::Assessor, StaffRole::Finance, StaffRole::Issuer);
        $this->give($this->approver, StaffRole::Approver, StaffRole::Finance, StaffRole::Issuer);
        $this->browser->loginUser($this->clerk);
    }

    public function testEachStepIsClosedToStaffWithoutItsRole(): void
    {
        $application = $this->apply($this->licenceType(), 1);
        $path = $this->pathOf($application);
        $this->give($this->clerk);
        $this->open($path);
        self::assertSelectorTextContains('body', 'The client has an estimate only');
        self::assertSelectorNotExists('form[name="assessment"]');
        $this->browser->request(Request::METHOD_POST, $path, ['assessment' => ['answers' => ['units' => '1', 'music_started' => '0'], 'recommended' => '1', 'notes' => 'x']]);
        self::assertSame(ApplicationStatus::Submitted, $this->reload($application)->getStatus());
        $this->open($path);
        $token = $this->token();

        foreach (['invoice', 'issue'] as $step) {
            $this->browser->request(Request::METHOD_POST, $path . '/' . $step, ['_token' => $token]);
            self::assertResponseStatusCodeSame(403);
        }

        $this->give($this->clerk, StaffRole::Assessor);
        $this->assess($application, 1);
        self::assertSelectorNotExists('form[action$="/invoice"]');

        $this->browser->loginUser($this->approver);
        $this->give($this->approver, StaffRole::Issuer);
        $this->open($path);
        // Nobody has to wait for an approver: the invoice can be made and sent.
        self::assertSelectorExists('form[action$="/bill"]');
        $this->browser->request(Request::METHOD_POST, $path, ['decision' => ['approve' => '1', 'reason' => 'x']]);
        self::assertSame(ApplicationStatus::Assessed, $this->reload($application)->getStatus());
    }

    public function testOnlyFinanceConfirmsPaymentsAndOnlyApproversRevoke(): void
    {
        $licence = $this->reload($this->issued());
        $payment = PaymentFactory::createOne(['company' => $licence->getCompany(), 'client' => $licence->getClient(), 'totalAmount' => 100, 'currencyCode' => 'USD', 'status' => PaymentStatus::Captured, 'completed' => new DateTimeImmutable()]);
        $this->give($this->approver, StaffRole::Assessor, StaffRole::Issuer);

        $this->open('/licensing/payments/' . $payment->getId()?->toBase58());
        self::assertSelectorNotExists('form[name="confirm_payment"]');
        self::assertSelectorTextContains('body', 'Waiting for someone with the role "Finance"');

        $path = '/licensing/licences/' . $licence->getId()?->toBase58();
        $this->open($path);
        self::assertSelectorNotExists('#revoke-modal');
        $this->browser->request(Request::METHOD_POST, $path . '/revoke', ['reason' => 'x']);
        self::assertResponseStatusCodeSame(403);

        foreach (['/licensing/staff', '/licensing/types/new'] as $page) {
            $this->browser->request(Request::METHOD_GET, $page);
            self::assertResponseStatusCodeSame(403);
        }

        $this->open('/licensing/types');
        self::assertSelectorNotExists('a[href="/licensing/types/new"], a[href="/licensing/staff"]');
    }

    public function testAnAdministratorGivesOutRolesButTheLastOneCannotStepDown(): void
    {
        $this->give($this->approver);
        $this->saveRoles($this->approver, StaffRole::Assessor, StaffRole::Finance);
        self::assertSelectorTextContains('body', 'Roles saved');
        self::assertSame([StaffRole::Assessor, StaffRole::Finance], $this->membership($this->approver)->getStaffRoles());
        $event = $this->em->getRepository(AuditEvent::class)->findOneBy(['action' => 'staff.roles_changed']);
        self::assertSame('STAFF_ASSESSOR, STAFF_FINANCE', $event?->getPayload()['after']);

        $this->saveRoles($this->clerk, StaffRole::Issuer);
        self::assertSelectorTextContains('.alert-danger', 'at least one administrator');
        self::assertTrue($this->membership($this->clerk)->hasStaffRole(StaffRole::Administrator));

        $this->saveRoles($this->approver, StaffRole::Administrator);
        $this->saveRoles($this->clerk, StaffRole::Issuer);
        self::assertResponseStatusCodeSame(403);
        self::assertSame([StaffRole::Issuer], $this->membership($this->clerk)->getStaffRoles());
    }

    public function testTheServerCommandGivesAPersonTheAdministratorRole(): void
    {
        $this->give($this->approver, StaffRole::Finance);
        $application = new Application($this->browser->getKernel());
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);

        self::assertSame(0, $tester->run(['command' => 'zamcops:staff:make-administrator', 'email' => $this->approver->getEmail()]));
        self::assertSame([StaffRole::Administrator, StaffRole::Finance], $this->membership($this->approver)->getStaffRoles());
        self::assertSame(1, $tester->run(['command' => 'zamcops:staff:make-administrator', 'email' => 'nobody@example.com']));
    }

    public function testRolesCannotBeGivenInAnotherCompany(): void
    {
        self::getContainer()->get('security.token_storage')->setToken(null);
        $company = $this->company->getId();
        $other = CompanyFactory::createOne();
        $stranger = UserFactory::createOne(['companies' => [$other]]);
        $membership = $this->em->getRepository(CompanyUser::class)->findOneBy(['user' => $stranger]);
        self::assertInstanceOf(CompanyUser::class, $membership);
        self::assertSame([StaffRole::Administrator], $membership->getStaffRoles(), 'The first member of a company administers it.');
        self::getContainer()->get(CompanySelector::class)->switchCompany($company);
        $this->browser->loginUser($this->clerk);

        $crawler = $this->open('/licensing/staff');
        self::assertStringNotContainsString((string) $stranger->getEmail(), $crawler->text());
        $token = (string) $crawler->filter('form[action^="/licensing/staff/"] input[name="_token"]')->attr('value');
        $this->browser->request(Request::METHOD_POST, '/licensing/staff/' . $membership->getId()->toBase58(), ['_token' => $token, 'roles' => ['STAFF_FINANCE']]);
        $this->browser->followRedirect();
        self::assertSelectorTextContains('.alert-danger', 'not a member of this company');
    }

    public function testAnInvoiceLoweredBelowTheFeeDoesNotReleaseTheLicence(): void
    {
        $application = $this->apply($this->licenceType(paymentFirst: true), 4);
        $this->assess($application, 3);
        $this->approve($application);
        $this->press('Create invoice and send');
        $invoice = $this->reload($application)->getInvoice();
        self::assertInstanceOf(Invoice::class, $invoice);

        foreach ($invoice->getLines() as $line) {
            $line->setPrice(100)->updateTotal();
        }

        $this->em->flush();
        $this->recordPayment($invoice);
        $this->open($this->pathOf($application));
        $this->browser->clickLink('Confirm payment');
        $this->browser->submitForm('Confirm and issue receipt', ['confirm_payment[method]' => '0', 'confirm_payment[evidence]' => 'STMT-1']);
        $this->open($this->pathOf($application));
        $this->press('Issue licence');

        self::assertSelectorTextContains('.alert-danger', 'less than the assessed licence fee');
    }

    public function testAnApplicationGoesFromTheFormToAnIssuedLicence(): void
    {
        $application = $this->apply($this->licenceType(paymentFirst: true), 4);
        self::assertSame(ApplicationStatus::Submitted, $this->reload($application)->getStatus());

        $this->assess($application, 3);
        self::assertSelectorNotExists('textarea[name="decision[reason]"]');

        $this->approve($application);
        $this->press('Create invoice and send');
        $invoice = $this->reload($application)->getInvoice();
        self::assertInstanceOf(Invoice::class, $invoice);
        // 100.00 base plus 3 verified venues at 50.00.
        self::assertSame('25000', (string) $invoice->getTotal()->toBigInteger());

        self::assertSelectorTextContains('body', 'once the invoice is paid in full');
        self::assertSelectorNotExists('form[action$="/issue"]');

        $payment = $this->recordPayment($invoice);
        $this->open('/licensing/payments');
        self::assertSelectorTextContains('body', 'Mosi Lodge');

        // Paid as far as the invoice goes, but nobody has checked that the money arrived.
        $this->open($this->pathOf($application));
        self::assertSelectorTextContains('body', 'has not been confirmed');
        self::assertSelectorNotExists('form[action$="/issue"]');

        $this->browser->clickLink('Confirm payment');
        $this->browser->submitForm('Confirm and issue receipt', ['confirm_payment[method]' => '0', 'confirm_payment[evidence]' => 'STMT-77']);
        $this->browser->followRedirect();
        self::assertSelectorTextContains('body', 'Download receipt ZAM-RCT-000001');
        self::assertSelectorTextContains('body', 'Bwalya Phiri');
        $this->open('/licensing/payments/' . $payment->getId()?->toBase58());
        self::assertSelectorNotExists('input[name="confirm_payment[evidence]"]');

        $this->open($this->pathOf($application));
        $this->press('Issue licence');
        self::assertSelectorTextContains('h1.doc-view-title', 'ZAM-LIC-000001');
        self::assertSelectorTextContains('body', '3 × venue');

        $this->browser->clickLink('Download PDF');
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        self::assertStringStartsWith('%PDF', (string) $this->browser->getResponse()->getContent());

        foreach (['/licensing/applications' => 'ZAM-APP-000001', '/licensing/licences' => 'ZAM-LIC-000001', '/licensing/documents' => 'ZAM-RCT-000001', '/licensing/types' => 'Public Performance'] as $path => $text) {
            $this->open($path);
            self::assertSelectorTextContains('body', $text);
        }
    }

    public function testAnUnconfirmedPaymentCannotReleaseALicenceEvenByPostingDirectly(): void
    {
        $application = $this->apply($this->licenceType(paymentFirst: true), 1);
        $this->assess($application, 1);
        $this->approve($application);
        $this->press('Create invoice and send');
        $invoice = $this->reload($application)->getInvoice();
        self::assertInstanceOf(Invoice::class, $invoice);
        $this->recordPayment($invoice);

        // The page offers no button, so borrow the token from another application's page.
        $other = $this->apply($application->getLicenceType(), 1);
        self::assertNotSame($other->getNumber(), $application->getNumber());
        $token = $this->token();
        $this->browser->request(Request::METHOD_POST, $this->pathOf($application) . '/issue', ['_token' => $token]);
        $this->browser->followRedirect();

        self::assertSelectorTextContains('.alert-danger', 'has not been confirmed yet');
        self::assertCount(0, $this->em->getRepository(Licence::class)->findAll());

        // The client paid 250.00 for a 150.00 fee: once confirmed, overpaying must not block the licence.
        $this->browser->clickLink('Confirm payment');
        $this->browser->submitForm('Confirm and issue receipt', ['confirm_payment[method]' => '1', 'confirm_payment[evidence]' => 'Slip 9']);
        $this->open($this->pathOf($application));
        $this->press('Issue licence');
        self::assertCount(1, $this->em->getRepository(Licence::class)->findAll());
    }

    public function testAnApplicationTheAssessorAdvisedAgainstCanOnlyBeRejected(): void
    {
        $application = $this->apply($this->licenceType(), 1);
        $this->assess($application, 1, recommended: false);

        $this->browser->loginUser($this->approver);
        $crawler = $this->open($this->pathOf($application));
        self::assertCount(1, $crawler->filter('input[name="decision[approve]"]'));

        $this->browser->submitForm('Save decision', ['decision[approve]' => '0', 'decision[reason]' => 'No premises']);
        $this->browser->followRedirect();
        self::assertSame(ApplicationStatus::Rejected, $this->reload($application)->getStatus());
        self::assertSelectorTextContains('body', 'No premises');
    }

    public function testALicenceIsRenewedAndRevoked(): void
    {
        $licence = $this->issued();
        $this->browser->clickLink('Renew');
        self::assertSelectorNotExists('[name="application[client]"]');
        $this->browser->submitForm('Renew and send invoice', ['application[answers][units]' => '2', 'application[answers][music_started]' => '0']);
        $this->browser->followRedirect();
        self::assertSelectorTextContains('body', 'ZAM-APP-000002');
        self::assertSelectorTextContains('body', $licence->getNumber());

        $this->open('/licensing/licences/' . $licence->getId()?->toBase58());
        $this->browser->submit($this->browser->getCrawler()->filter('form[action$="/revoke"]')->form(['reason' => 'Terms broken']));
        $this->browser->followRedirect();
        self::assertSame(LicenceStatus::Revoked, $this->reload($licence)->getStatus());
        self::assertSelectorNotExists('#revoke-modal');
    }

    public function testAWithdrawnApplicationIsClosed(): void
    {
        $application = $this->apply($this->licenceType(), 1);
        $this->press('Withdraw application');

        self::assertSame(ApplicationStatus::Withdrawn, $this->reload($application)->getStatus());
        self::assertSelectorTextContains('body', 'This application is closed');
    }

    public function testStepsNeedAValidToken(): void
    {
        $application = $this->apply($this->licenceType(), 1);
        $this->browser->request(Request::METHOD_POST, $this->pathOf($application) . '/withdraw', ['_token' => 'nope']);

        self::assertSame(ApplicationStatus::Submitted, $this->reload($application)->getStatus());
    }

    public function testLicenceTypesAreAddedAndRepriced(): void
    {
        $this->open('/licensing/types/new');
        $fields = [
            'licence_type[code]' => 'brd',
            'licence_type[name]' => 'Broadcasting',
            'licence_type[base_fee]' => '1500.50',
            'licence_type[unit_fee]' => '0',
            'licence_type[unit_label]' => 'station',
            'licence_type[validity_months]' => '12',
        ];
        $this->browser->submitForm('Save', $fields);
        self::assertResponseRedirects('/licensing/types');

        $type = $this->em->getRepository(LicenceType::class)->findOneBy(['code' => 'BRD']);
        self::assertInstanceOf(LicenceType::class, $type);
        self::assertSame('150050', (string) $this->reload($type)->getBaseFee());
        self::assertTrue($type->isPaymentRequiredBeforeIssue());

        $this->open('/licensing/types/new');
        $this->browser->submitForm('Save', $fields);
        self::assertSelectorTextContains('body', 'already uses this code');

        $this->open('/licensing/types/' . $type->getId()?->toBase58());
        self::assertInputValueSame('licence_type[base_fee]', '1500.50');
        $this->browser->submitForm('Save', ['licence_type[base_fee]' => '-1']);
        self::assertSelectorTextContains('body', 'A fee cannot be negative');
        $this->browser->submitForm('Save', ['licence_type[base_fee]' => '2000', 'licence_type[active]' => false]);
        self::assertResponseRedirects('/licensing/types');
        self::assertSame('200000', (string) $this->reload($type)->getBaseFee());
        self::assertFalse($this->reload($type)->isActive());
    }

    public function testTheFeeComesFromTheTariffAndTheAssessorsAnswersOnly(): void
    {
        $this->client = ClientFactory::createOne(['company' => $this->company, 'currencyCode' => 'ZMW', 'archived' => null]);
        $type = LicenceType::forTariff(Tariff::Restaurants, 'ZMW');
        $this->em->persist($type);
        $this->em->flush();

        // Leaving a question open brings the form back, now with the questions of the tariff.
        $this->postApplication($type, ['answers' => ['restaurant' => 'restaurant_1', 'music_started' => '0']]);
        self::assertSelectorTextContains('body', 'Please answer this');
        self::assertInputValueSame('application[answers][seats]', '');

        // An amount sent along is not looked at.
        $this->postApplication($type, ['total' => '1', 'answers' => ['restaurant' => 'restaurant_1', 'seats' => '40', 'music_started' => '0', 'total' => '1']], ['estimate' => '1']);
        self::assertResponseRedirects();
        $this->browser->followRedirect();
        self::assertSelectorTextContains('body', 'Type 1: exclusive or upmarket');
        self::assertSelectorTextContains('body', '1,500.00');
        $application = $this->em->getRepository(LicenceApplication::class)->findOneBy([]);
        self::assertInstanceOf(LicenceApplication::class, $application);

        $this->browser->submitForm('Save assessment', ['assessment[answers][seats]' => '120', 'assessment[recommended]' => '1', 'assessment[notes]' => 'Counted']);
        $this->browser->followRedirect();
        // 50 × 25 + 25 × 18 + 25 × 16 + 20 × 11.
        self::assertSelectorTextContains('body', '2,320.00');
        self::assertSelectorTextContains('body', 'Exclusive restaurant: seats above 100, each');
        self::assertSelectorTextContains('body', '20 × ');
    }

    public function testATariffsRatesAndThePriceIndexAreSetByTheChiefLicensingOfficer(): void
    {
        $type = LicenceType::forTariff(Tariff::Nightclubs, 'ZMW');
        $this->em->persist($type);
        $this->em->flush();

        $this->open('/licensing/types/' . $type->getId()?->toBase58());
        self::assertInputValueSame('licence_type[rate_disco_50]', '3000.00');
        $this->browser->submitForm('Save', ['licence_type[rate_disco_50]' => '3250.50', 'licence_type[rate_revenue_percent]' => '1.75']);
        self::assertResponseRedirects('/licensing/types');
        $rates = $this->reload($type)->getRates();
        self::assertSame(325050, $rates['disco_50']);
        self::assertSame(175, $rates['revenue_percent']);
        self::assertSame(250000, $rates['disco_30']);

        $crawler = $this->open('/licensing/types');
        self::assertSelectorTextContains('body', 'Size, or a share of revenue');
        $form = $crawler->filter('form[action$="/price-index"]')->form(['index' => '104.5']);
        $this->browser->submit($form);
        self::assertSame(10450, $this->reload($type)->getPriceIndex());
        self::assertNotNull($this->em->getRepository(AuditEvent::class)->findOneBy(['action' => 'tariffs.price_index']));

        // Not even by an administrator
        $this->give($this->clerk, StaffRole::Administrator, StaffRole::Assessor);
        $this->browser->request(Request::METHOD_POST, '/licensing/types/price-index', $form->getPhpValues());
        self::assertResponseStatusCodeSame(403);
        $this->browser->request(Request::METHOD_GET, '/licensing/types/new');
        self::assertResponseStatusCodeSame(403);
        $this->open('/licensing/types');
        self::assertSelectorNotExists('form[action$="/price-index"]');
        self::assertSelectorNotExists('a[href^="/licensing/types/"]');
    }

    public function testAnUndecidedFeeIsNotChargedUntilTheChiefLicensingOfficerSetsIt(): void
    {
        $this->client = ClientFactory::createOne(['company' => $this->company, 'currencyCode' => 'ZMW', 'archived' => null]);
        $type = LicenceType::forTariff(Tariff::Hotels, 'ZMW');
        $this->em->persist($type);
        $this->em->flush();
        $lodge = ['answers' => ['establishment' => 'lodge', 'has_bar' => '0', 'has_restaurant' => '0', 'rooms' => '20', 'music_started' => '0']];

        $this->postApplication($type, $lodge);
        self::assertSelectorTextContains('body', 'The Chief Licensing Officer has to set it');
        self::assertCount(0, $this->em->getRepository(LicenceApplication::class)->findAll());

        $this->open('/dashboard');
        self::assertSelectorTextContains('body', 'Tariffs with a fee to decide');
        $this->open('/licensing/types');
        self::assertSelectorTextContains('.alert-warning', 'Hotels, Motels, Lodges');

        $this->open('/licensing/types/' . $type->getId()?->toBase58());
        $this->browser->submitForm('Save', ['licence_type[rate_lodge_rooms_to_50]' => '900']);
        self::assertResponseRedirects('/licensing/types');

        $this->postApplication($type, $lodge);
        self::assertResponseRedirects();
        $this->browser->followRedirect();
        self::assertSelectorTextContains('body', '900.00');
        // The larger lodges are still undecided
        $this->open('/licensing/types');
        self::assertSelectorTextContains('.alert-warning', 'Hotels, Motels, Lodges');
    }

    public function testAClientBilledInAnotherCurrencyIsRefused(): void
    {
        $this->client->setCurrencyCode('ZMW');
        $this->client = ClientFactory::createOne(['company' => $this->company, 'currencyCode' => 'ZMW', 'archived' => null]);
        $this->submitApplication($this->licenceType(), 1);

        self::assertSelectorTextContains('body', 'This client is billed in ZMW');
        self::assertCount(0, $this->em->getRepository(LicenceApplication::class)->findAll());
    }

    public function testAnotherCompanysRecordsAreNotFound(): void
    {
        $licence = $this->issued();
        self::getContainer()->get('security.token_storage')->setToken(null);
        $other = CompanyFactory::createOne();
        $this->browser->loginUser(UserFactory::createOne(['companies' => [$other]]));
        $this->browser->enableReboot();

        foreach (['/licensing/licences/' . $licence->getId()?->toBase58(), $this->pathOf($licence->getApplication())] as $path) {
            $this->browser->request(Request::METHOD_GET, $path);
            self::assertResponseStatusCodeSame(404);
        }
    }

    public function testListsAreExportedAsTheyReadOnTheScreen(): void
    {
        $licence = $this->issued();

        foreach (['documents' => 'Licence', 'types' => 'Yes'] as $grid => $text) {
            $this->browser->request(Request::METHOD_GET, '/datagrid/export?format=csv&grid=licensing_' . $grid . '_grid');
            self::assertResponseIsSuccessful();
            self::assertStringContainsString($text, (string) $this->browser->getResponse()->getContent());
        }

        self::assertStringContainsString('venue', (string) $this->browser->getResponse()->getContent(), 'What the tariff is charged by.');
        $this->browser->request(Request::METHOD_GET, '/datagrid/export?format=csv&grid=licensing_documents_grid');
        self::assertMatchesRegularExpression('/' . $licence->getNumber() . ',("?)Licence/', (string) $this->browser->getResponse()->getContent());
    }

    public function testVisitorsAreSentToTheLogin(): void
    {
        $this->browser->restart();

        foreach (['applications', 'licences', 'payments', 'documents', 'types'] as $page) {
            $this->browser->request(Request::METHOD_GET, '/licensing/' . $page);
            self::assertResponseRedirects();
            self::assertStringContainsString('/login', (string) $this->browser->getResponse()->headers->get('Location'));
        }
    }

    public function testTheNightlyCommandExpiresOldLicences(): void
    {
        $licence = $this->reload($this->issued());
        new ReflectionProperty($licence, 'validUntil')->setValue($licence, new DateTimeImmutable('yesterday'));
        $this->em->flush();

        \assert(self::$kernel !== null);
        $application = new Application(self::$kernel);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'zamcops:licences:expire']);

        self::assertStringContainsString('Marked 1 licence(s) as expired', $tester->getDisplay());
        self::assertCount(1, $this->em->getRepository(Licence::class)->findBy(['status' => LicenceStatus::Expired]));
        self::assertCount(1, $this->em->getRepository(IssuedDocument::class)->findAll());
    }

    public function testATariffAddedByTheOfficerFollowsTheSameRulesAsTheOthers(): void
    {
        $old = $this->licenceType();
        $this->open('/licensing/types');
        $this->browser->submit($this->browser->getCrawler()->filter('form[action$="/price-index"]')->form(['index' => '110']));
        self::assertSame(11_000, $this->reload($old)->getPriceIndex());

        // A tariff that is added later is priced at today's level too.
        $this->open('/licensing/types/new');
        $this->browser->submitForm('Save', ['licence_type[code]' => 'FAIR', 'licence_type[name]' => 'Fairs', 'licence_type[base_fee]' => '100', 'licence_type[unit_fee]' => '50', 'licence_type[unit_label]' => 'stall', 'licence_type[validity_months]' => '12']);
        $type = $this->em->getRepository(LicenceType::class)->findOneBy(['code' => 'FAIR']);
        self::assertInstanceOf(LicenceType::class, $type);
        self::assertSame(11_000, $type->getPriceIndex());

        $this->client = ClientFactory::createOne(['company' => $this->company, 'currencyCode' => $type->getCurrency(), 'archived' => null]);
        $this->postApplication($type, ['answers' => ['units' => '3', 'music_started' => '1']]);
        self::assertSelectorTextContains('body', 'How many (stall)');
        self::assertSelectorTextContains('body', 'Is this the first time the client registers');

        $this->postApplication($type, ['answers' => ['units' => '3', 'music_started' => '1', 'new_registration' => '0', 'discount' => '1']], ['estimate' => '1']);
        self::assertResponseRedirects();
        $application = $this->em->getRepository(LicenceApplication::class)->findOneBy([]);
        self::assertInstanceOf(LicenceApplication::class, $application);
        $this->assess($application, 2);
        // (100 + 2 × 50) plus 10%, times two, less 5%.
        self::assertSelectorTextContains('body', '418.00');
        self::assertSelectorTextContains('body', 'Music used without a licence');

        $this->press('Create invoice and send');
        self::assertSame('41800', (string) $this->reload($application)->getInvoice()?->getTotal()->toBigInteger());
    }

    private function give(User $user, StaffRole ...$roles): void
    {
        $this->membership($user)->setStaffRoles(array_values($roles));
        $this->em->flush();
    }

    private function membership(User $user): CompanyUser
    {
        $membership = $this->em->getRepository(CompanyUser::class)->findOneBy(['user' => $user->getId()]);
        self::assertInstanceOf(CompanyUser::class, $membership);
        $this->em->refresh($membership);

        return $membership;
    }

    private function saveRoles(User $user, StaffRole ...$roles): void
    {
        $form = $this->open('/licensing/staff')->filter('form[action$="' . $this->membership($user)->getId()->toBase58() . '"]')->form();
        $values = $form->getPhpValues();
        $values['roles'] = array_column($roles, 'value');
        $this->browser->request(Request::METHOD_POST, $form->getUri(), $values);
        $this->browser->followRedirect();
    }

    private function licenceType(bool $paymentFirst = false): LicenceType
    {
        $type = new LicenceType('PUB', 'Public Performance', 'USD', BigInteger::of(10000), BigInteger::of(5000), 12, 'venue', $paymentFirst);
        $this->em->persist($type);
        $this->em->flush();

        return $type;
    }

    private function submitApplication(LicenceType $type, int $units): void
    {
        // As an estimate, so that the application waits for the steps tested here.
        $this->postApplication($type, ['answers' => ['units' => (string) $units, 'music_started' => '0']], ['estimate' => '1']);
    }

    /**
     * What follows from the chosen type is added to the page by the browser, so it is posted here as it would be there.
     *
     * @param array<string, mixed>  $values
     * @param array<string, string> $extra
     */
    private function postApplication(LicenceType $type, array $values, array $extra = []): void
    {
        $token = $this->open('/licensing/applications/new')->filter('input[name="application[_token]"]')->attr('value');
        $this->browser->request(Request::METHOD_POST, '/licensing/applications/new', ['application' => [
            'client' => (string) $this->client->getId(),
            'type' => (string) $type->getId(),
            '_token' => $token,
        ] + $values] + $extra);
    }

    private function apply(LicenceType $type, int $units): LicenceApplication
    {
        $this->submitApplication($type, $units);
        self::assertResponseRedirects();
        $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        $application = $this->em->getRepository(LicenceApplication::class)->findOneBy([], ['number' => 'DESC']);
        self::assertInstanceOf(LicenceApplication::class, $application);

        return $application;
    }

    private function assess(LicenceApplication $application, int $units, bool $recommended = true): void
    {
        $this->open($this->pathOf($application));
        $this->browser->submitForm('Save assessment', ['assessment[answers][units]' => (string) $units, 'assessment[recommended]' => $recommended ? '1' : '0', 'assessment[notes]' => 'Visited']);
        $this->browser->followRedirect();
        self::assertSame(ApplicationStatus::Assessed, $this->reload($application)->getStatus());
    }

    private function approve(LicenceApplication $application): void
    {
        $this->browser->loginUser($this->approver);
        $this->open($this->pathOf($application));
        $this->browser->submitForm('Save decision', ['decision[approve]' => '1', 'decision[reason]' => 'Meets criteria']);
        $this->browser->followRedirect();
        self::assertSame(ApplicationStatus::Approved, $this->reload($application)->getStatus());
    }

    private function issued(): Licence
    {
        $application = $this->apply($this->licenceType(), 1);
        $this->assess($application, 1);
        $this->approve($application);
        $this->press('Issue licence');
        $licence = $this->em->getRepository(Licence::class)->findOneBy(['application' => $application]);
        self::assertInstanceOf(Licence::class, $licence);

        return $licence;
    }

    private function recordPayment(Invoice $invoice): Payment
    {
        $invoice = $this->reload($invoice);
        $payment = PaymentFactory::createOne(['company' => $invoice->getCompany(), 'client' => $invoice->getClient(), 'invoice' => $invoice, 'totalAmount' => 25000, 'currencyCode' => 'USD', 'status' => PaymentStatus::Captured, 'completed' => new DateTimeImmutable()]);
        self::getContainer()->get(InvoiceSettlement::class)->refresh($invoice);

        return $payment;
    }

    /**
     * Every request starts with an empty entity manager, so what it changed has to be read again.
     *
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    private function reload(object $entity): object
    {
        \assert(method_exists($entity, 'getId'));
        $id = $entity->getId();
        $this->em->clear();
        $fresh = $this->em->find($entity::class, $id);
        self::assertInstanceOf($entity::class, $fresh);

        return $fresh;
    }

    private function press(string $button): void
    {
        // A dialog's own button repeats the text of the one that opens it.
        $this->browser->submit($this->browser->getCrawler()->filter('form button')->reduce(static fn (Crawler $node): bool => trim($node->text()) === $button)->form());
        $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
    }

    private function open(string $path): Crawler
    {
        $crawler = $this->browser->request(Request::METHOD_GET, $path);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function token(): string
    {
        return (string) $this->browser->getCrawler()->filter('form[action$="/withdraw"] input[name="_token"]')->attr('value');
    }

    private function pathOf(LicenceApplication $application): string
    {
        return '/licensing/applications/' . $application->getId()?->toBase58();
    }
}
