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
use SolidInvoice\ClientBundle\Entity\Address;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Test\Factory\ClientFactory;
use SolidInvoice\ClientBundle\Test\Factory\ContactFactory;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\CoreBundle\Entity\CompanyUser;
use SolidInvoice\CoreBundle\Entity\Discount;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\FinanceBundle\Entity\PaymentProof;
use SolidInvoice\FinanceBundle\Entity\Receipt;
use SolidInvoice\FinanceBundle\Enum\VerificationMethod;
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\FinanceBundle\Service\PaymentVerifier;
use SolidInvoice\FinanceBundle\Service\ReceiptIssuer;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Entity\Line;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\InvoiceBundle\Test\Factory\InvoiceFactory;
use SolidInvoice\LicensingBundle\Entity\IssuedDocument;
use SolidInvoice\LicensingBundle\Entity\Licence;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidInvoice\LicensingBundle\Enum\ApplicationStatus;
use SolidInvoice\LicensingBundle\Enum\DocumentKind;
use SolidInvoice\LicensingBundle\Message\ConfirmProvenPayment;
use SolidInvoice\LicensingBundle\Message\Handler\ConfirmProvenPaymentHandler;
use SolidInvoice\LicensingBundle\Message\Handler\IssueLicenceHandler;
use SolidInvoice\LicensingBundle\Message\Handler\LicensePaidInvoiceHandler;
use SolidInvoice\LicensingBundle\Message\Handler\ReprintLicenceHandler;
use SolidInvoice\LicensingBundle\Message\Handler\SendToClientHandler;
use SolidInvoice\LicensingBundle\Message\IssueLicence;
use SolidInvoice\LicensingBundle\Message\LicensePaidInvoice;
use SolidInvoice\LicensingBundle\Message\ReprintLicence;
use SolidInvoice\LicensingBundle\Message\SendToClient;
use SolidInvoice\LicensingBundle\Twig\Components\DirectInvoiceForm;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidInvoice\PaymentBundle\Event\PaymentCompleteEvent;
use SolidInvoice\PaymentBundle\Event\PaymentEvents;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentFactory;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentMethodFactory;
use SolidInvoice\UserBundle\Entity\User;
use SolidInvoice\UserBundle\Test\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Zenstruck\Mailer\Test\InteractsWithMailer;
use function iterator_to_array;
use function str_repeat;

/**
 * A client on the books is invoiced at the amount the officer types, with no application form.
 */
#[Group('functional')]
final class DirectInvoiceTest extends WebTestCase
{
    use EnsureApplicationInstalled;
    use InteractsWithLiveComponents;
    use InteractsWithMailer;

    private KernelBrowser $browser;

    private EntityManagerInterface $em;

    private LicenceType $type;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $_SERVER['SOLIDINVOICE_SINGLE_OFFICE'] = '1';
        $_SERVER['SOLIDINVOICE_MAILER_DSN'] = 'failover(null://null)';
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->type = new LicenceType('A', 'Lodge', 'ZMW', BigInteger::of(100_000), BigInteger::of(0), 12, 'room', true);
        $this->type->setCompany($this->em()->getReference(Company::class, $this->company->getId()));
        $this->em()->persist($this->type);
        $this->em()->flush();
    }

    protected function tearDown(): void
    {
        unset($_SERVER['SOLIDINVOICE_SINGLE_OFFICE'], $_SERVER['SOLIDINVOICE_MAILER_DSN']);
        parent::tearDown();
    }

    public function testTheTypedAmountIsInvoicedAndEmailedAtOnce(): void
    {
        $this->signIn(StaffRole::Finance);
        $client = $this->client('owner@mosi.example');

        $this->send($client, '1500');

        $application = $this->em->getRepository(LicenceApplication::class)->findOneBy([]);
        self::assertInstanceOf(LicenceApplication::class, $application);
        self::assertSame(ApplicationStatus::Approved, $application->getStatus());
        self::assertSame(7, $application->getUnits());
        $invoice = $application->getInvoice();
        self::assertInstanceOf(Invoice::class, $invoice);
        self::assertSame(InvoiceStatus::Pending, $invoice->getStatus());
        self::assertSame('150000', (string) $invoice->getTotal()->toBigInteger());
        $this->mailer()->sentEmails()->whereTo('owner@mosi.example')->assertCount(1);

        $this->browser->request('GET', '/licensing/applications/' . $application->getId()?->toBase58());
        self::assertResponseIsSuccessful();
    }

    public function testChoosingTheLicenceShowsWhatElseItNeeds(): void
    {
        $officer = $this->signIn(StaffRole::Finance);
        // With a second licence on offer, neither is chosen for the officer.
        $other = new LicenceType('B', 'Guest house', 'ZMW', BigInteger::of(50_000), BigInteger::of(0), 12, 'room', true);
        $other->setCompany($this->em->getReference(Company::class, $this->company->getId()));
        $this->em->persist($other);
        $this->em->flush();
        // Rendering a form outside a request needs one with a session.
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::getContainer()->get('request_stack')->push($request);
        $form = $this->createLiveComponent(name: DirectInvoiceForm::class, client: $this->browser)->actingAs($officer);
        self::assertStringNotContainsString('direct_invoice[answers][units]', (string) $form->render());

        $form->set('direct_invoice.type', (string) $this->type->getId());

        self::assertStringContainsString('direct_invoice[answers][units]', (string) $form->render());
    }

    public function testACurrentLicenceOfTheSameTypeIsRenewed(): void
    {
        $this->signIn(StaffRole::Finance);
        $client = $this->client(null);
        $this->send($client, '1500');
        $first = $this->em->getRepository(LicenceApplication::class)->findOneBy([]);
        self::assertInstanceOf(LicenceApplication::class, $first);
        $licence = new Licence('ZAM-LIC-000900', str_repeat('a', 32), $first, 7, new DateTimeImmutable('-1 month'), new DateTimeImmutable('+11 months'), 'x', 'Officer', new DateTimeImmutable());
        $licence->setCompany($this->em->getReference(Company::class, $this->company->getId()));
        $this->em->persist($licence);
        $this->em->flush();

        $this->send($client, '1600');

        $second = $this->em->getRepository(LicenceApplication::class)->findOneBy([], ['number' => 'DESC']);
        self::assertInstanceOf(LicenceApplication::class, $second);
        self::assertSame($licence->getNumber(), $second->getRenews()?->getNumber());
    }

    public function testAnOfficerWithoutTheFinanceRoleCanOpenIt(): void
    {
        $this->signIn(StaffRole::Assessor);

        $this->browser->request('GET', '/licensing/invoices/new');

        self::assertResponseIsSuccessful();
    }

    public function testPayingItBringsTheLicence(): void
    {
        $officer = $this->signIn(StaffRole::Finance);
        $client = $this->client('owner@mosi.example');
        $this->send($client, '1500');
        $application = $this->em->getRepository(LicenceApplication::class)->findOneBy([]);
        self::assertInstanceOf(LicenceApplication::class, $application);
        $invoice = $application->getInvoice();
        self::assertInstanceOf(Invoice::class, $invoice);
        $this->pay($officer, $client, $invoice);
        $this->work();

        self::assertCount(1, $this->em->getRepository(Licence::class)->findAll());
    }

    public function testSavingAPaymentWithItsProofBringsTheLicenceWithNoOtherStep(): void
    {
        $this->signIn(StaffRole::Finance);
        $client = $this->client('owner@mosi.example');
        $this->send($client, '1500');
        $invoice = $this->em->getRepository(Invoice::class)->findOneBy([]);
        self::assertInstanceOf(Invoice::class, $invoice);
        $method = PaymentMethodFactory::createOne(['company' => $this->company, 'name' => 'Bank transfer', 'gatewayName' => 'office_bank', 'factoryName' => 'offline', 'internal' => true, 'enabled' => true]);

        $page = '/payments/create/' . $invoice->getUuid();
        $token = $this->browser->request('GET', $page)->filter('input[name="payment[_token]"]');
        $slip = (string) tempnam(sys_get_temp_dir(), 'slip');
        file_put_contents($slip, "%PDF-1.4\ntransfer advice");
        $this->browser->request('POST', $page, ['payment' => [
            'payment_method' => (string) $method->getId(),
            'amount' => '1500.00',
            'reference' => 'TT-9',
            'proof_matches' => '1',
            '_token' => $token->count() > 0 ? $token->attr('value') : 'csrf-token',
        ]], ['payment' => ['proof' => new UploadedFile($slip, 'advice.pdf', 'application/pdf', null, true)]], ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects();
        $this->work();

        self::assertCount(1, $this->em->getRepository(Licence::class)->findAll());
    }

    public function testCreateInvoiceAsksWhichLicenceItIsFor(): void
    {
        $this->signIn(StaffRole::Assessor);
        $client = $this->client(null);

        $this->browser->request('GET', '/invoices/create/' . $client->getId());
        self::assertResponseRedirects('/licensing/invoices/new?client=' . $client->getId());

        // The only licence on offer is chosen already.
        $page = $this->browser->followRedirect();
        self::assertSame((string) $this->type->getId(), $page->filter('select[name="direct_invoice[type]"] option[selected]')->attr('value'));
        self::assertCount(1, $page->filter('input[name="direct_invoice[answers][units]"]'));

        $this->browser->click($page->selectLink('Not for a licence? Create an invoice for something else')->link());
        self::assertResponseIsSuccessful();
        self::assertRouteSame('_invoices_create');
    }

    public function testAFullyPaidInvoiceGetsItsLicenceWithNobodyAsking(): void
    {
        $officer = $this->signIn(StaffRole::Finance);
        $client = $this->client('owner@mosi.example');
        $client->addAddress(new Address()->setStreet1('Manda Hill')->setCity('Lusaka')->setCompany($this->em->getReference(Company::class, $this->company->getId())));
        $this->em->flush();
        $invoice = InvoiceFactory::createOne(['company' => $this->company, 'client' => $client, 'status' => InvoiceStatus::Pending, 'archived' => null, 'discount' => new Discount(), 'lines' => [new Line()->setDescription('Copyright fee')->setPrice(150_000)->setQty(1)]]);
        $this->pay($officer, $client, $invoice);
        $this->work();

        self::assertCount(1, $this->em->getRepository(Licence::class)->findAll());
        // The licence says which shop it is for.
        $printed = $this->em->getRepository(IssuedDocument::class)->findOneBy(['kind' => DocumentKind::Licence]);
        self::assertInstanceOf(IssuedDocument::class, $printed);
        self::assertSame($client->getName() . ' - Manda Hill, Lusaka', $printed->getFacts()['client']);
        self::assertCount(1, $this->em->getRepository(Invoice::class)->findAll(), 'The client is not billed twice');
    }

    public function testALicencePrintedWithoutItsLocationIsPrintedAgainWhenTheServerStarts(): void
    {
        $officer = $this->signIn(StaffRole::Finance);
        $client = $this->client('owner@mosi.example');
        $invoice = InvoiceFactory::createOne(['company' => $this->company, 'client' => $client, 'status' => InvoiceStatus::Pending, 'archived' => null, 'discount' => new Discount(), 'lines' => [new Line()->setDescription('Copyright fee')->setPrice(150_000)->setQty(1)]]);
        $this->pay($officer, $client, $invoice);
        $this->work();
        $printed = $this->em->getRepository(IssuedDocument::class)->findOneBy(['kind' => DocumentKind::Licence]);
        self::assertInstanceOf(IssuedDocument::class, $printed);
        $before = $printed->getSha256();
        $client->addAddress(new Address()->setStreet1('Manda Hill')->setCity('Lusaka')->setCompany($this->em->getReference(Company::class, $this->company->getId())));
        $this->em->flush();

        $application = new Application(self::$kernel);
        $application->setAutoExit(false);
        $command = new ApplicationTester($application);
        self::assertSame(0, $command->run(['command' => 'zamcops:licences:catch-up']), $command->getDisplay());
        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
        $this->work();

        $this->em->refresh($printed);
        self::assertSame($client->getName() . ' - Manda Hill, Lusaka', $printed->getFacts()['client']);
        self::assertNotSame($before, $printed->getSha256());
        self::assertCount(1, $this->em->getRepository(IssuedDocument::class)->findBy(['kind' => DocumentKind::Licence]));
    }

    public function testMoneyTakenEarlierIsCaughtUpWhenTheServerStarts(): void
    {
        $officer = $this->signIn(StaffRole::Finance);
        $client = $this->client('owner@mosi.example');
        $invoice = InvoiceFactory::createOne(['company' => $this->company, 'client' => $client, 'status' => InvoiceStatus::Pending, 'archived' => null, 'discount' => new Discount(), 'lines' => [new Line()->setDescription('Copyright fee')->setPrice(150_000)->setQty(1)]]);
        $method = PaymentMethodFactory::createOne(['company' => $this->company, 'name' => 'Bank transfer', 'gatewayName' => 'bank_transfer', 'factoryName' => 'offline', 'internal' => true, 'enabled' => true]);
        $payment = PaymentFactory::createOne(['company' => $this->company, 'client' => $client, 'invoice' => $invoice, 'method' => $method, 'totalAmount' => 150_000, 'currencyCode' => 'ZMW', 'status' => PaymentStatus::Captured, 'completed' => new DateTimeImmutable()]);
        self::getContainer()->get(EventDispatcherInterface::class)->dispatch(new PaymentCompleteEvent($payment), PaymentEvents::PAYMENT_COMPLETE);
        // Recorded with its proof, and never confirmed.
        $this->em->persist(new PaymentProof($payment, '%PDF-1.4', 'application/pdf', str_repeat('a', 64), (string) $officer->getUserIdentifier(), new DateTimeImmutable()));
        $this->em->flush();
        $this->work();
        self::assertSame([], $this->em->getRepository(Licence::class)->findAll());

        $application = new Application(self::$kernel);
        $application->setAutoExit(false);
        $command = new ApplicationTester($application);
        self::assertSame(0, $command->run(['command' => 'zamcops:licences:catch-up']), $command->getDisplay());
        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
        $this->work();

        self::assertCount(1, $this->em->getRepository(Licence::class)->findAll());
        self::assertCount(1, $this->em->getRepository(Receipt::class)->findAll());
    }

    public function testALicenceCanBeAddedToAPaidInvoiceThatHasNone(): void
    {
        $officer = $this->signIn(StaffRole::Finance);
        $client = $this->client('owner@mosi.example');
        $invoice = InvoiceFactory::createOne(['company' => $this->company, 'client' => $client, 'status' => InvoiceStatus::Pending, 'archived' => null, 'discount' => new Discount(), 'lines' => [new Line()->setDescription('Copyright fee')->setPrice(150_000)->setQty(1)]]);
        // With two on offer the software cannot know which was paid for.
        $this->em->persist(new LicenceType('B', 'Guest house', 'ZMW', BigInteger::of(50_000), BigInteger::of(0), 12, 'room', true)->setCompany($this->em->getReference(Company::class, $this->company->getId())));
        $this->em->flush();
        $this->pay($officer, $client, $invoice);
        $this->work();
        self::assertSame([], $this->em->getRepository(Licence::class)->findAll());

        $url = '/licensing/invoices/' . $invoice->getId()?->toBase58() . '/licence';
        $token = $this->browser->request('GET', $url)->filter('input[name="direct_invoice[_token]"]')->attr('value');
        $this->browser->request('POST', $url, ['direct_invoice' => ['type' => (string) $this->type->getId(), 'answers' => ['units' => '7'], '_token' => $token]]);
        self::assertResponseRedirects();
        $this->work();

        self::assertCount(1, $this->em->getRepository(Licence::class)->findAll());
        self::assertCount(1, $this->em->getRepository(Invoice::class)->findAll(), 'The client is not billed twice');
    }

    private function pay(User $officer, Client $client, Invoice $invoice): void
    {
        $actor = new Actor((string) $officer->getId()->toBase58(), 'Officer');
        $method = PaymentMethodFactory::createOne(['company' => $this->company, 'name' => 'Bank transfer', 'gatewayName' => 'bank_transfer', 'factoryName' => 'offline', 'internal' => true, 'enabled' => true]);
        $payment = PaymentFactory::createOne(['company' => $this->company, 'client' => $client, 'invoice' => $invoice, 'method' => $method, 'totalAmount' => 150_000, 'currencyCode' => 'ZMW', 'status' => PaymentStatus::Captured, 'completed' => new DateTimeImmutable()]);
        self::getContainer()->get(EventDispatcherInterface::class)->dispatch(new PaymentCompleteEvent($payment), PaymentEvents::PAYMENT_COMPLETE);
        self::getContainer()->get(PaymentVerifier::class)->verify($payment, VerificationMethod::BankStatement, 'STMT-1', $actor);
        self::getContainer()->get(ReceiptIssuer::class)->issue($payment, $actor);
    }

    private function signIn(StaffRole $role): User
    {
        // The first member of a company is its administrator, so somebody else comes first.
        UserFactory::createOne(['companies' => [$this->company]]);
        $officer = UserFactory::createOne(['totpSecret' => 'JBSWY3DPEHPK3PXP', 'companies' => [$this->company]]);
        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
        $membership = $this->em()->getRepository(CompanyUser::class)->findOneBy(['user' => $officer->getId()]);
        self::assertInstanceOf(CompanyUser::class, $membership);
        $membership->setStaffRoles([$role]);
        $this->em()->flush();
        $this->em = $this->em();
        $this->browser->loginUser($officer);
        PaymentMethodFactory::createOne(['company' => $this->company, 'name' => 'Mobile money', 'gatewayName' => 'mobile-money', 'factoryName' => 'lenco', 'internal' => false, 'enabled' => true, 'config' => ['api_token' => 'x', 'sandbox' => false]]);

        return $officer;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function send(Client $client, string $amount): void
    {
        $token = $this->browser->request('GET', '/licensing/invoices/new')->filter('input[name="direct_invoice[_token]"]')->attr('value');
        $this->browser->request('POST', '/licensing/invoices/new', ['direct_invoice' => [
            'client' => (string) $client->getId(),
            'type' => (string) $this->type->getId(),
            'amount' => $amount,
            'answers' => ['units' => '7'],
            '_token' => $token,
        ]]);
        self::assertResponseRedirects();
        $this->work();
        $this->browser->followRedirect();
    }

    private function client(?string $email): Client
    {
        $client = ClientFactory::createOne(['company' => $this->company, 'currencyCode' => 'ZMW', 'name' => 'Mosi Lodge', 'archived' => null]);

        if (null !== $email) {
            $client->addContact(ContactFactory::createOne(['client' => $client, 'company' => $this->company, 'email' => $email]));
        }

        return $client;
    }

    /** Does what the background worker does, until there is nothing left to do. */
    private function work(): void
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        while ([] !== $envelopes = iterator_to_array($transport->get())) {
            foreach ($envelopes as $envelope) {
                $transport->ack($envelope);
                $message = $envelope->getMessage();

                match (true) {
                    $message instanceof SendToClient => (self::getContainer()->get(SendToClientHandler::class))($message),
                    $message instanceof IssueLicence => (self::getContainer()->get(IssueLicenceHandler::class))($message),
                    $message instanceof LicensePaidInvoice => (self::getContainer()->get(LicensePaidInvoiceHandler::class))($message),
                    $message instanceof ReprintLicence => (self::getContainer()->get(ReprintLicenceHandler::class))($message),
                    $message instanceof ConfirmProvenPayment => (self::getContainer()->get(ConfirmProvenPaymentHandler::class))($message),
                    default => null,
                };

                self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
            }
        }
    }
}
