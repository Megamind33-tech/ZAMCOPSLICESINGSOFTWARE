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
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use PHPUnit\Framework\Attributes\Group;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Enum\ChainBilling;
use SolidInvoice\ClientBundle\Test\Factory\ClientFactory;
use SolidInvoice\ClientBundle\Test\Factory\ContactFactory;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\CoreBundle\Entity\CompanyUser;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\FinanceBundle\Enum\VerificationMethod;
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\FinanceBundle\Service\PaymentVerifier;
use SolidInvoice\FinanceBundle\Service\ReceiptIssuer;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Entity\Line;
use SolidInvoice\LicensingBundle\Entity\Licence;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidInvoice\LicensingBundle\Exception\LicensingException;
use SolidInvoice\LicensingBundle\Message\Handler\IssueLicenceHandler;
use SolidInvoice\LicensingBundle\Message\Handler\SendToClientHandler;
use SolidInvoice\LicensingBundle\Message\IssueLicence;
use SolidInvoice\LicensingBundle\Message\SendToClient;
use SolidInvoice\LicensingBundle\Report\IncomeReport;
use SolidInvoice\LicensingBundle\Service\Chains;
use SolidInvoice\LicensingBundle\Service\ClientOfficers;
use SolidInvoice\LicensingBundle\Service\LicensingWorkflow;
use SolidInvoice\LicensingBundle\Service\TariffInstaller;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Entity\PaymentMethod;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidInvoice\PaymentBundle\Event\PaymentCompleteEvent;
use SolidInvoice\PaymentBundle\Event\PaymentEvents;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentFactory;
use SolidInvoice\UserBundle\Entity\User;
use SolidInvoice\UserBundle\Test\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Zenstruck\Mailer\Test\InteractsWithMailer;
use Zenstruck\Mailer\Test\TestEmail;
use function array_fill;
use function array_map;
use function array_values;
use function count;
use function file_put_contents;
use function is_string;
use function iterator_to_array;
use function sort;
use function sys_get_temp_dir;
use function unlink;

/**
 * Chains of shops, whose head office pays for all of them at once or which leave it to each shop.
 */
#[Group('functional')]
final class ChainTest extends WebTestCase
{
    use EnsureApplicationInstalled;
    use InteractsWithMailer;

    private KernelBrowser $browser;

    private EntityManagerInterface $em;

    private Client $chain;

    private Actor $clerk;

    private ?LicenceType $type = null;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $_SERVER['SOLIDINVOICE_SINGLE_OFFICE'] = '1';
        $_SERVER['SOLIDINVOICE_MAILER_DSN'] = 'failover(null://null)';
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->clerk = new Actor('u-clerk', 'Clerk');
        $this->chain = $this->client('Kwacha Stores', 'head@kwacha.example');
    }

    protected function tearDown(): void
    {
        unset($_SERVER['SOLIDINVOICE_SINGLE_OFFICE'], $_SERVER['SOLIDINVOICE_MAILER_DSN']);
        parent::tearDown();
    }

    public function testTheHeadOfficePaysAtOnceAndEachShopGetsItsOwnLicence(): void
    {
        $this->pays(ChainBilling::Together);
        $kitwe = $this->approved($this->shop('Kitwe'), 100_000);
        $ndola = $this->approved($this->shop('Ndola'), 100_000);

        $invoices = $this->workflow()->invoiceTogether($this->chain, [$kitwe, $ndola], $this->clerk);
        self::assertCount(1, $invoices);
        self::assertSame($this->chain, $invoices[0]->getClient());
        self::assertSame('200000', (string) $invoices[0]->getTotal()->toBigInteger());
        self::assertSame(['Kwacha Stores Kitwe, Shops: licence fee (' . $kitwe->getNumber() . ')', 'Kwacha Stores Ndola, Shops: licence fee (' . $ndola->getNumber() . ')'], array_map(static fn (Line $line): string => $line->getName(), array_values($invoices[0]->getLines()->toArray())));
        self::assertSame(['head@kwacha.example' => 1], $this->work());

        // Enough for one shop, but the invoice is for all of them.
        $this->pay($invoices[0], 100_000);
        self::assertSame(['head@kwacha.example' => 1], $this->work());
        self::assertSame([], $this->licences());
        $this->emails('head@kwacha.example')[1]->assertHtmlContains('To get the licences of your shops')->assertHtmlContains('1,000.00');

        $this->pay($invoices[0], 100_000);
        self::assertSame(['head@kwacha.example' => 3, 'kitwe@kwacha.example' => 1, 'ndola@kwacha.example' => 1], $this->work());
        self::assertSame(['Kwacha Stores Kitwe', 'Kwacha Stores Ndola'], $this->licences());
        $finance = $this->person('Finance', StaffRole::Finance);
        $this->open($finance, '/licensing/chains/' . $this->chain->getId());
        $this->browser->clickLink('Renew');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.page-body', 'Kwacha Stores Kitwe');
        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
        $this->emails('head@kwacha.example')[2]->assertSubjectContains('receipt')->assertHtmlContains('The licence of each shop follows');
        $this->emails('kitwe@kwacha.example')[0]->assertSubjectContains('licence')->assertHtmlContains('Kwacha Stores Kitwe');

        // The money counts once, although it is for two licences.
        $year = self::getContainer()->get(IncomeReport::class)->year((int) new DateTimeImmutable()->format('Y'));
        self::assertSame('200000', (string) $year['totals']['ZMW']['invoiced']);
        self::assertSame('200000', (string) $year['totals']['ZMW']['received']);
    }

    public function testShopsThatPayForThemselvesAreDealtWithOneByOne(): void
    {
        $this->pays(ChainBilling::Separately);
        $kitwe = $this->approved($this->shop('Kitwe'), 100_000);
        $ndola = $this->approved($this->shop('Ndola'), 100_000);
        $this->workflow()->invoice($kitwe, $this->clerk);
        $this->workflow()->invoice($ndola, $this->clerk);
        self::assertSame(['kitwe@kwacha.example' => 1, 'ndola@kwacha.example' => 1], $this->work());

        self::assertInstanceOf(Invoice::class, $kitwe->getInvoice());
        $this->pay($kitwe->getInvoice(), 100_000);
        self::assertSame(['kitwe@kwacha.example' => 2], $this->work());
        self::assertSame(['Kwacha Stores Kitwe'], $this->licences());

        $this->refused('pay for themselves', fn () => $this->workflow()->invoiceTogether($this->chain, [$ndola], $this->clerk));
    }

    public function testWhatIsRefused(): void
    {
        $this->pays(ChainBilling::Together);
        $kitwe = $this->shop('Kitwe');
        $application = $this->approved($kitwe, 100_000);
        $this->refused('from the page of the chain', fn () => $this->workflow()->invoice($application, $this->clerk));
        $this->refused('at least one', fn () => $this->workflow()->invoiceTogether($this->chain, [], $this->clerk));
        $this->refused('is not a shop of', fn () => $this->workflow()->invoiceTogether($this->chain, [$this->approved($this->client('Mosi Lodge', 'mosi@example.com'), 100_000)], $this->clerk));
        $this->refused('not waiting for an invoice', fn () => $this->workflow()->invoiceTogether($this->chain, [$this->apply($kitwe)], $this->clerk));
        $this->workflow()->invoiceTogether($this->chain, [$application], $this->clerk);
        $this->refused('not waiting for an invoice', fn () => $this->workflow()->invoiceTogether($this->chain, [$application], $this->clerk));

        $chains = self::getContainer()->get(Chains::class);
        $other = $this->client('Other Stores', 'other@example.com');
        $this->refused('Say first how', fn () => $chains->join($other, $kitwe, $this->clerk));
        $chains->setBilling($other, ChainBilling::Separately, $this->clerk);
        $this->refused('already belongs to', fn () => $chains->join($other, $kitwe, $this->clerk));
        $this->refused('is a chain itself', fn () => $chains->join($this->chain, $other, $this->clerk));
        $this->refused('of itself', fn () => $chains->join($this->chain, $this->chain, $this->clerk));
        $this->refused('itself a shop', fn () => $chains->setBilling($kitwe, ChainBilling::Together, $this->clerk));
        $this->refused('already a client called', fn () => $this->shop('Kitwe'));
    }

    public function testAShopOfAChainPaysTheMinimumOfAChain(): void
    {
        self::getContainer()->get(TariffInstaller::class)->install($this->company);
        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
        $type = $this->em->getRepository(LicenceType::class)->findOneBy(['code' => 'PS']);
        self::assertInstanceOf(LicenceType::class, $type);
        $this->chain = $this->em->find(Client::class, $this->chain->getId()) ?? $this->chain;
        $this->pays(ChainBilling::Separately);
        $answers = ['area' => 10, 'employees' => 1, 'hours_per_day' => 8, 'days_per_year' => 300, 'chain_store' => false, 'music_started' => false, 'new_registration' => true, 'discount' => false];
        $application = $this->workflow()->apply($this->shop('Kitwe'), $type, $answers, $this->clerk);
        self::assertTrue($application->getAnswers()['chain_store']);
        $this->workflow()->submit($application, $this->clerk);

        self::assertTrue($this->workflow()->assess($application, $answers, true, 'Seen', $this->clerk)->getAnswers()['chain_store']);
        self::assertFalse($this->workflow()->apply($this->client('Corner Shop', 'corner@example.com'), $type, $answers, $this->clerk)->getAnswers()['chain_store']);
    }

    public function testAChainGetsNoDiscount(): void
    {
        $this->pays(ChainBilling::Together);
        $kitwe = $this->approved($this->shop('Kitwe'), 100_000, ['discount' => true]);
        self::assertFalse($kitwe->getAnswers()['discount']);
        $this->approved($this->client('Corner Shop', 'corner@example.com'), 95_000, ['discount' => true]);
    }

    public function testManyShopsAreAddedFromAnExcelFile(): void
    {
        $this->pays(ChainBilling::Together);
        $this->shop('Kitwe');
        $this->browser->loginUser($this->person('Finance', StaffRole::Finance));
        $this->browser->request('GET', '/licensing/chains/shops.xlsx');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Disposition', 'attachment; filename=shops.xlsx');
        $response = $this->browser->getResponse();
        self::assertInstanceOf(BinaryFileResponse::class, $response);

        // Excel stores a mobile number as a number, and without its first zero.
        $head = ['Name of the shop', 'Street or shopping centre', 'Town', "Manager's first name", "Manager's last name", "Manager's email", "Manager's mobile number"];
        $kitwe = ['Kwacha Stores KITWE', '', '', 'Somebody', 'Else', 'else@kwacha.example', ''];
        $ndola = ['Kwacha Stores Ndola', 'Broadway', 'Ndola', 'Ruth', 'Zulu', 'ruth@kwacha.example', 977_123_456];
        $solwezi = ['Kwacha Stores Solwezi', '', 'Solwezi', 'Moses', '', 'moses@kwacha.example', '+260 966 123 456'];

        $this->client('Mosi Lodge', 'mosi@example.com');
        $this->upload([$head, $ndola, [], ['Kwacha Stores Choma', '', '', '', '', 'nobody', '12'], $ndola, ['Mosi Lodge', '', '', 'A', '', 'a@example.com', '']]);
        self::assertResponseStatusCodeSame(422);
        $said = $this->browser->getCrawler()->filter('.page-body .alert')->text();

        foreach (["Row 4: Manager's first name: This value should not be blank", "Row 4: Manager's email: This value is not a valid email", "Row 4: Manager's mobile number: This is not a complete mobile number", 'Row 5: Kwacha Stores Ndola is in row 2 already', 'Row 6: There is already a client called Mosi Lodge'] as $problem) {
            self::assertStringContainsString($problem, $said);
        }

        self::assertSame(['Kwacha Stores Kitwe'], $this->shops());

        $before = count($this->mailer()->sentEmails()->all());
        $this->upload([$head, $kitwe, $ndola, $solwezi]);
        self::assertResponseRedirects();
        self::assertCount($before, $this->mailer()->sentEmails()->all(), 'Nobody wants a message for every shop.');
        $this->browser->followRedirect();
        self::assertSelectorTextContains('.page-body', 'Shops added: 2. Already registered: 1.');
        self::assertSelectorTextContains('.page-body', 'ruth@kwacha.example');
        self::assertSame(['Kwacha Stores Kitwe', 'Kwacha Stores Ndola', 'Kwacha Stores Solwezi'], $this->shops());
        self::assertSame(['+260 966 123 456', '0977123456'], $this->em->getConnection()->fetchFirstColumn('SELECT value FROM custom_field_value ORDER BY value'));

        $this->upload([$head]);
        self::assertSelectorTextContains('.page-body .alert', 'There are no shops in the file');
        $this->upload([['Shop', 'Place'], ['Kwacha Stores Mongu', 'Mongu']]);
        self::assertSelectorTextContains('.page-body .alert', 'The file could not be read');
        $this->upload([$head, ...array_fill(0, 201, $solwezi)]);
        self::assertSelectorTextContains('.page-body .alert', 'at most');
        $this->upload('PK but not a workbook');
        self::assertResponseStatusCodeSame(422);
        self::assertCount(3, $this->shops());
    }

    public function testStaffRunAChainFromItsPage(): void
    {
        $this->browser->loginUser($this->person('Finance', StaffRole::Finance));
        $this->browser->request('GET', '/licensing/chains');
        self::assertResponseIsSuccessful();
        $token = $this->browser->getCrawler()->filter('#chain__token')->attr('value');
        $this->browser->request('POST', '/licensing/chains', ['chain' => ['client' => (string) $this->chain->getId(), 'billing' => 'together', '_token' => $token]]);
        self::assertResponseRedirects();
        $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.page-title', 'Kwacha Stores and its shops');

        $shop = ['shop[name]' => 'Kwacha Stores Kitwe', 'shop[city]' => 'Kitwe', 'shop[first_name]' => 'Ruth', 'shop[email]' => 'ruth@kwacha.example', 'shop[mobile]' => '12'];
        $this->browser->submitForm('Add shop', $shop);
        self::assertSelectorTextContains('.page-body', 'This is not a complete mobile number');
        $this->browser->submitForm('Add shop', ['shop[mobile]' => '0977 123 456'] + $shop);
        self::assertResponseRedirects();
        $this->browser->followRedirect();
        self::assertSelectorTextContains('.page-body', 'ruth@kwacha.example');
        self::assertSelectorTextContains('.page-body', 'No licence');

        $kitwe = $this->em->getRepository(Client::class)->findOneBy(['name' => 'Kwacha Stores Kitwe']);
        self::assertInstanceOf(Client::class, $kitwe);
        self::assertSame($this->chain->getId()?->toBase58(), $kitwe->getChain()?->getId()?->toBase58());
        $this->browser->request('GET', '/clients/view/' . $kitwe->getId());
        self::assertSelectorTextContains('.client-hero-meta', 'Shop of Kwacha Stores');
        $this->browser->request('GET', '/licensing/applications/new?client=' . $kitwe->getId());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Kwacha Stores Kitwe', (string) $this->browser->getResponse()->getContent());

        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
        $kitwe = $this->em->find(Client::class, $kitwe->getId());
        self::assertInstanceOf(Client::class, $kitwe);
        $application = $this->approved($kitwe, 100_000);
        $this->browser->request('GET', '/licensing/applications/' . $application->getId());
        self::assertSelectorTextContains('.page-body', 'Kwacha Stores pays for all its shops together');
        $this->browser->request('GET', '/licensing/chains/' . $this->chain->getId());
        $this->browser->submitForm('Send one invoice to Kwacha Stores');
        $this->browser->followRedirect();
        self::assertSelectorExists('.page-body td a[href*="/invoices/view/"]');
        self::assertSelectorNotExists('input[name="applications[]"]');

        $this->browser->submitForm('Remove from chain');
        $this->browser->followRedirect();
        self::assertSelectorTextContains('.page-body', 'No shops yet');

        // The invoice of the head office is no longer something the shop could be charged for again.
        $this->browser->request('GET', '/licensing/applications/' . $application->getId());
        self::assertResponseIsSuccessful();
    }

    public function testAnOfficerWithoutFinanceInvoicesAChain(): void
    {
        $this->pays(ChainBilling::Together);
        $officer = $this->person('Mary', StaffRole::Assessor);
        $this->chain->setOfficerId($officer->getId());
        $this->em->flush();
        $this->browser->loginUser($officer);
        $this->browser->request('POST', '/licensing/chains/' . $this->chain->getId() . '/invoice');
        // Not refused: without a token it only goes back to the chain.
        self::assertResponseRedirects();
        $this->browser->request('GET', '/licensing/chains');
        self::assertSelectorTextContains('.page-body', 'Kwacha Stores');
    }

    public function testOneOfficerLooksAfterAChainThatPaysTogether(): void
    {
        [$mary, $john, $grace] = [$this->person('Mary', StaffRole::Assessor), $this->person('John', StaffRole::Assessor), $this->person('Grace', StaffRole::Approver)];
        [$chainId, $officers] = [(string) $this->chain->getId()?->toBase58(), self::getContainer()->get(ClientOfficers::class)];
        $this->chain->setOfficerId($mary->getId());
        $this->em->flush();
        $this->pays(ChainBilling::Separately);
        $kitwe = $this->shop('Kitwe');
        self::assertSame($mary->getId()->toBase58(), $kitwe->getOfficerId()?->toBase58());

        // While each shop pays for itself, each can have an officer of its own.
        $officers->give([(string) $kitwe->getId()?->toBase58()], $john->getId()->toBase58(), $this->clerk);
        self::assertSame($john->getId()->toBase58(), $kitwe->getOfficerId()->toBase58());
        $this->pays(ChainBilling::Together);
        self::assertSame($mary->getId()->toBase58(), $kitwe->getOfficerId()->toBase58());
        $this->refused('Hand over the chain', fn () => $officers->give([(string) $kitwe->getId()?->toBase58()], $john->getId()->toBase58(), $this->clerk));
        $officers->give([$chainId], $john->getId()->toBase58(), $this->clerk);
        self::assertSame($john->getId()->toBase58(), $kitwe->getOfficerId()->toBase58());

        // Whoever approved a shop can still open it once the head office has the invoice.
        $application = $this->approved($kitwe, 100_000, approver: $grace);
        $this->workflow()->invoiceTogether($this->chain, [$application], $this->clerk);
        $chains = self::getContainer()->get(Chains::class);
        $page = '/licensing/applications/' . $application->getId();
        $this->open($grace, $page);
        self::assertSelectorTextContains('.page-body', 'Kwacha Stores');
        $this->open($mary, '/licensing/chains/' . $this->chain->getId(), 404);

        // The shop moved on to another officer, but the invoice stayed with the head office.
        $this->chain = $this->em->find(Client::class, $this->chain->getId()) ?? $this->chain;
        $kitwe = $this->em->find(Client::class, $kitwe->getId()) ?? $kitwe;
        $chains->leave($this->chain, $kitwe, $this->clerk);
        $officers->give([(string) $kitwe->getId()?->toBase58()], $mary->getId()->toBase58(), $this->clerk);
        $this->open($mary, $page);
        self::assertSelectorTextContains('.page-body', 'which another officer looks after');
    }

    /**
     * @param list<list<int|string>>|string $content
     */
    private function upload(array | string $content): void
    {
        $path = new Filesystem()->tempnam(sys_get_temp_dir(), 'test', '.xlsx');

        if (is_string($content)) {
            file_put_contents($path, $content);
        } else {
            $writer = new Writer();
            $writer->openToFile($path);
            $writer->addRows(array_map(Row::fromValues(...), $content));
            $writer->close();
        }

        $this->browser->request('GET', '/licensing/chains/' . $this->chain->getId());
        $form = $this->browser->getCrawler()->selectButton('Upload shops')->form();
        $file = $form['shops[file]'];
        self::assertInstanceOf(FileFormField::class, $file);
        $file->upload($path);
        $this->browser->submit($form);
        unlink($path);
    }

    /**
     * @return list<string>
     */
    private function shops(): array
    {
        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());

        return array_map(static fn (Client $shop): string => (string) $shop->getName(), self::getContainer()->get(Chains::class)->shops($this->chain));
    }

    private function open(User $user, string $page, int $status = 200): void
    {
        $this->em->clear();
        $this->browser->loginUser($user);
        $this->browser->request('GET', $page);
        self::assertResponseStatusCodeSame($status);
    }

    private function refused(string $why, callable $operation): void
    {
        try {
            $operation();
        } catch (LicensingException $e) {
            self::assertStringContainsString($why, $e->getMessage());

            return;
        }

        self::fail('This should have been refused: ' . $why);
    }

    private function workflow(): LicensingWorkflow
    {
        return self::getContainer()->get(LicensingWorkflow::class);
    }

    private function pays(ChainBilling $billing): void
    {
        self::getContainer()->get(Chains::class)->setBilling($this->chain, $billing, $this->clerk);
    }

    private function shop(string $town): Client
    {
        return self::getContainer()->get(Chains::class)->open($this->chain, ['name' => 'Kwacha Stores ' . $town, 'first_name' => 'Manager', 'email' => mb_strtolower($town) . '@kwacha.example', 'city' => $town], $this->clerk);
    }

    private function client(string $name, string $email): Client
    {
        $client = ClientFactory::createOne(['company' => $this->company, 'currencyCode' => 'ZMW', 'name' => $name, 'archived' => null]);
        $client->addContact(ContactFactory::createOne(['client' => $client, 'company' => $this->company, 'email' => $email]));

        return $client;
    }

    private function person(string $name, StaffRole ...$roles): User
    {
        $user = UserFactory::createOne(['firstName' => $name, 'lastName' => 'Banda', 'totpSecret' => 'JBSWY3DPEHPK3PXP', 'enabled' => true, 'verified' => true, 'companies' => [$this->company]]);
        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
        $membership = $this->em->getRepository(CompanyUser::class)->findOneBy(['user' => $user->getId()]);
        self::assertInstanceOf(CompanyUser::class, $membership);
        $membership->setStaffRoles(array_values($roles));
        $this->em->flush();

        return $user;
    }

    private function apply(Client $client): LicenceApplication
    {
        if (! $this->type instanceof LicenceType || ! $this->em->contains($this->type)) {
            $this->type = new LicenceType('SHOP', 'Shops', 'ZMW', BigInteger::of(100_000), BigInteger::zero(), 12, 'shop', true);
            $this->type->setCompany($this->em->getReference(Company::class, $this->company->getId()));
            $this->em->persist($this->type);
            $this->em->flush();
        }

        return $this->workflow()->apply($client, $this->type, ['units' => 1, 'music_started' => false], $this->clerk);
    }

    /**
     * @param array<string, bool> $answers
     */
    private function approved(Client $client, int $fee, array $answers = [], ?User $approver = null): LicenceApplication
    {
        $application = $this->apply($client);
        $this->workflow()->submit($application, $this->clerk);
        $assessment = $this->workflow()->assess($application, ['units' => 1, 'music_started' => false] + $answers, true, 'Seen', $this->clerk);
        self::assertSame((string) $fee, (string) $assessment->getTotalFee());
        $this->workflow()->decide($application, true, 'In order', new Actor($approver?->getId()->toBase58() ?? 'u-approver', 'Approver'));

        return $application;
    }

    private function pay(Invoice $invoice, int $amount): Payment
    {
        $method = $this->em->getRepository(PaymentMethod::class)->findOneBy(['gatewayName' => 'bank_transfer']);
        $payment = PaymentFactory::createOne(['company' => $this->company, 'client' => $invoice->getClient(), 'invoice' => $invoice, 'method' => $method, 'totalAmount' => $amount, 'currencyCode' => 'ZMW', 'status' => PaymentStatus::Captured, 'completed' => new DateTimeImmutable()]);
        self::getContainer()->get(EventDispatcherInterface::class)->dispatch(new PaymentCompleteEvent($payment), PaymentEvents::PAYMENT_COMPLETE);
        self::getContainer()->get(PaymentVerifier::class)->verify($payment, VerificationMethod::BankStatement, 'STMT', $this->clerk);
        self::getContainer()->get(ReceiptIssuer::class)->issue($payment, $this->clerk);

        return $payment;
    }

    /**
     * @return list<string> whom they are for
     */
    private function licences(): array
    {
        $names = array_map(static fn (Licence $licence): string => (string) $licence->getClient()->getName(), $this->em->getRepository(Licence::class)->findAll());
        sort($names);

        return $names;
    }

    /**
     * @return list<TestEmail>
     */
    private function emails(string $address): array
    {
        return $this->mailer()->sentEmails()->whereTo($address)->all();
    }

    /**
     * Does what the background worker does.
     *
     * @return array<string, int> how many emails each address got from it
     */
    private function work(): array
    {
        $addresses = ['head@kwacha.example', 'kitwe@kwacha.example', 'ndola@kwacha.example'];
        $before = array_map(fn (string $address): int => count($this->emails($address)), $addresses);
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        while ([] !== $envelopes = iterator_to_array($transport->get())) {
            foreach ($envelopes as $envelope) {
                $transport->ack($envelope);
                $message = $envelope->getMessage();

                match (true) {
                    $message instanceof SendToClient => (self::getContainer()->get(SendToClientHandler::class))($message),
                    $message instanceof IssueLicence => (self::getContainer()->get(IssueLicenceHandler::class))($message),
                    default => null,
                };

                self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
            }
        }

        $got = [];

        foreach ($addresses as $i => $address) {
            $got[$address] = count($this->emails($address)) - $before[$i];
        }

        return array_filter($got);
    }
}
