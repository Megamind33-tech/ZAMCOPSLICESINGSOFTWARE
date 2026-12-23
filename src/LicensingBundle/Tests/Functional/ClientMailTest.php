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
use SolidInvoice\ClientBundle\Test\Factory\ContactFactory;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\CoreBundle\Entity\CompanyUser;
use SolidInvoice\FinanceBundle\Enum\VerificationMethod;
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\FinanceBundle\Service\PaymentVerifier;
use SolidInvoice\FinanceBundle\Service\ReceiptIssuer;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\LicensingBundle\Entity\IssuedDocument;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidInvoice\LicensingBundle\Message\Handler\SendToClientHandler;
use SolidInvoice\LicensingBundle\Message\SendToClient;
use SolidInvoice\LicensingBundle\Service\ClientMail;
use SolidInvoice\LicensingBundle\Service\DocumentStorage;
use SolidInvoice\LicensingBundle\Service\LicensingWorkflow;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidInvoice\PaymentBundle\Event\PaymentCompleteEvent;
use SolidInvoice\PaymentBundle\Event\PaymentEvents;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentFactory;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentMethodFactory;
use SolidInvoice\UserBundle\Entity\User;
use SolidInvoice\UserBundle\Test\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Twig\Environment;
use Zenstruck\Mailer\Test\InteractsWithMailer;
use Zenstruck\Mailer\Test\TestEmail;
use function count;
use function iterator_to_array;
use function number_format;

#[Group('functional')]
final class ClientMailTest extends WebTestCase
{
    use EnsureApplicationInstalled;
    use InteractsWithMailer;

    private KernelBrowser $browser;

    private EntityManagerInterface $em;

    private Client $client;

    private User $user;

    private Actor $clerk;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $_SERVER['SOLIDINVOICE_SINGLE_OFFICE'] = '1';
        $_SERVER['SOLIDINVOICE_MAILER_DSN'] = 'testWithoutAMailAccountNothingCountsAsSent' === $this->name() ? 'null://null' : 'failover(null://null)';
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->user = UserFactory::createOne(['totpSecret' => 'JBSWY3DPEHPK3PXP', 'companies' => [$this->company], 'email' => 'clerk@zamcops.example']);
        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->client = ClientFactory::createOne(['company' => $this->company, 'currencyCode' => 'ZMW', 'name' => 'Mosi Lodge', 'archived' => null]);
        $this->clerk = new Actor('u-clerk', 'Clerk');
        $this->browser->loginUser($this->user);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['SOLIDINVOICE_SINGLE_OFFICE'], $_SERVER['SOLIDINVOICE_MAILER_DSN']);
        parent::tearDown();
    }

    public function testARaisedInvoiceIsEmailedWithItsPdfAndPaymentLink(): void
    {
        $this->contact('owner@mosi.example');
        $this->contact('accounts@mosi.example');
        PaymentMethodFactory::createOne(['company' => $this->company, 'factoryName' => 'lenco', 'internal' => false, 'enabled' => true, 'config' => ['api_token' => 'x', 'sandbox' => false]]);
        $invoice = $this->invoiced();

        // Not from within the request: it goes out once the invoice is saved.
        self::assertCount(0, $this->toClient());
        $this->work();

        self::assertCount(1, $this->toClient());
        $this->toClient()[0]->assertTo('owner@mosi.example')->assertTo('accounts@mosi.example')
            ->assertHtmlContains('/payments/create/' . $invoice->getUuid())
            ->assertHasFile('invoice_' . $invoice->getInvoiceId() . '.pdf');
        self::assertCount(2, $invoice->getUsers());

        $this->browser->request(Request::METHOD_GET, '/licensing/applications/' . $this->em->getRepository(LicenceApplication::class)->findOneBy(['invoice' => $invoice])?->getId()?->toBase58());
        self::assertSelectorTextContains('body', 'Emailed to owner@mosi.example, accounts@mosi.example');
        $this->browser->submitForm('Email it again');
        $this->work();
        self::assertCount(2, $this->toClient());
        $this->browser->followRedirect();
        self::assertSelectorTextContains('body', 'The email is on its way');
    }

    public function testAPartlyPaidInvoiceSaysWhatIsLeft(): void
    {
        $this->contact('owner@mosi.example');
        $invoice = $this->invoiced();
        $total = (int) (string) $invoice->getTotal();
        $this->recordPayment($invoice, 30_000);
        $this->work();
        $sent = count($this->toClient());

        self::getContainer()->get(ClientMail::class)->queue($invoice);
        $this->work();
        $this->em->refresh($invoice);
        self::assertSame($total - 30_000, (int) (string) $invoice->getBalance());

        $left = number_format(($total - 30_000) / 100, 2);
        self::assertCount($sent + 1, $this->toClient());
        $this->toClient()[$sent]->assertHtmlContains($left)->assertHtmlContains('300.00');

        $pdf = self::getContainer()->get(Environment::class)->render('@SolidInvoiceInvoice/Pdf/invoice.html.twig', ['invoice' => $invoice]);
        self::assertStringContainsString($left, $pdf);
        self::assertStringContainsString('300.00', $pdf);
    }

    public function testAReceiptIsEmailedOnceThePaymentIsConfirmedAndNotBefore(): void
    {
        $this->contact('owner@mosi.example');
        $invoice = $this->invoiced();
        $this->work();
        $payment = $this->recordPayment($invoice);
        $this->work();

        self::assertCount(1, $this->toClient(), 'Only the invoice: no receipt for a payment that nobody confirmed.');

        $this->browser->request(Request::METHOD_GET, '/invoices/payments/' . $payment->getId() . '/receipt/download');
        self::assertResponseRedirects('/licensing/payments/' . $payment->getId()?->toBase58());
        $this->browser->request(Request::METHOD_GET, '/invoices/payments/' . $payment->getId());
        self::assertSelectorNotExists('#send-receipt-modal');

        $payment = $this->em->find(Payment::class, $payment->getId());
        self::assertInstanceOf(Payment::class, $payment);
        self::getContainer()->get(PaymentVerifier::class)->verify($payment, VerificationMethod::BankStatement, 'STMT-1', $this->clerk);
        self::getContainer()->get(ReceiptIssuer::class)->issue($payment, $this->clerk);
        $this->work();

        $document = $this->em->getRepository(IssuedDocument::class)->findOneBy([]);
        self::assertInstanceOf(IssuedDocument::class, $document);
        $email = $this->mailer()->sentEmails()->whereSubjectContains($document->getNumber());
        $email->assertCount(1);
        $email->first()->assertTo('owner@mosi.example')->assertHtmlContains('/verify/document/' . $document->getVerificationCode())->assertHasFile($document->getNumber() . '.pdf');
        self::assertSame(self::getContainer()->get(DocumentStorage::class)->read($document), $email->first()->inner()->getAttachments()[0]->getBody(), 'The PDF is the one that was issued.');

        $this->browser->request(Request::METHOD_GET, '/invoices/payments/' . $payment->getId() . '/receipt/download');
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        self::assertStringContainsString($document->getNumber(), (string) $this->browser->getResponse()->headers->get('Content-Disposition'));
    }

    public function testStaffSeeWhyAnEmailDidNotGoOut(): void
    {
        $invoice = $this->invoiced();
        $this->work();
        self::assertStringContainsString('no contact with an email address', $this->last($invoice));

        $this->contact('owner@mosi.example');
        $message = new SendToClient(SendToClient::INVOICE, $invoice->getId(), $this->company->getId());
        $handler = self::getContainer()->get(SendToClientHandler::class);
        $handler->onFailure($this->failure($message, true));
        self::assertStringContainsString('no contact with an email address', $this->last($invoice), 'It is still being tried.');
        $handler->onFailure($this->failure($message, false));
        self::assertStringContainsString('mail server did not accept it', $this->last($invoice));
        self::assertCount(0, $this->toClient());
    }

    public function testWithoutAMailAccountNothingCountsAsSent(): void
    {
        $this->contact('owner@mosi.example');
        $invoice = $this->invoiced();
        $this->work();

        self::assertStringContainsString('No mail account is connected', $this->last($invoice));
        $this->browser->request(Request::METHOD_GET, '/settings?section=email');
        self::assertSelectorTextContains('body', 'No mail account is connected');
        self::assertSelectorExists('form[action="/settings/test-email"] button[disabled]');
    }

    public function testAnAdministratorCanTryOutTheMailAccount(): void
    {
        $this->browser->request(Request::METHOD_GET, '/settings?section=email');
        self::assertResponseIsSuccessful();
        $this->browser->submitForm('Send me a test email');
        self::assertResponseRedirects('/settings?section=email');

        $this->mailer()->sentEmails()->whereSubject('Test email from ZAMCOPS')->assertCount(1)->first()->assertTo('clerk@zamcops.example');
    }

    public function testOnlyAdministratorsReachTheMailAndPaymentAccounts(): void
    {
        $this->em->getRepository(CompanyUser::class)->findOneBy(['user' => $this->user->getId()])?->setStaffRoles([]);
        $this->em->flush();

        foreach (['/settings', '/payments/methods'] as $page) {
            $this->browser->request(Request::METHOD_GET, $page);
            self::assertResponseStatusCodeSame(403);
        }

        $this->browser->request(Request::METHOD_GET, '/dashboard');
        self::assertSelectorNotExists('a[href="/settings"], a[href="/payments/methods"]');
    }

    private function contact(string $email): void
    {
        $this->client->addContact(ContactFactory::createOne(['client' => $this->client, 'company' => $this->company, 'email' => $email]));
    }

    private function invoiced(): Invoice
    {
        $type = new LicenceType('A', 'Lodge', 'ZMW', BigInteger::of(100000), BigInteger::of(0), 12, 'room', true);
        $type->setCompany($this->em->getReference(Company::class, $this->company->getId()));
        $this->em->persist($type);
        $this->em->flush();

        $workflow = self::getContainer()->get(LicensingWorkflow::class);
        $application = $workflow->apply($this->client, $type, ['units' => 1, 'music_started' => false], $this->clerk);
        $workflow->submit($application, $this->clerk);
        $workflow->assess($application, ['units' => 1, 'music_started' => false], true, 'Inspected', new Actor('u-assessor', 'Assessor'));
        $workflow->invoice($application, $this->clerk);

        $invoice = $application->getInvoice();
        self::assertInstanceOf(Invoice::class, $invoice);

        return $invoice;
    }

    private function recordPayment(Invoice $invoice, ?int $amount = null): Payment
    {
        $payment = PaymentFactory::createOne(['company' => $this->company, 'client' => $this->client, 'invoice' => $invoice, 'method' => PaymentMethodFactory::createOne(['company' => $this->company, 'name' => 'Bank transfer', 'gatewayName' => 'bank_transfer', 'factoryName' => 'offline', 'internal' => true, 'enabled' => true]), 'totalAmount' => $amount ?? (int) (string) $invoice->getBalance(), 'currencyCode' => 'ZMW', 'status' => PaymentStatus::Captured, 'completed' => new DateTimeImmutable()]);
        self::getContainer()->get(EventDispatcherInterface::class)->dispatch(new PaymentCompleteEvent($payment), PaymentEvents::PAYMENT_COMPLETE);

        return $payment;
    }

    /** Does what the background worker does with the queued emails. */
    private function work(): void
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        foreach (iterator_to_array($transport->get()) as $envelope) {
            $transport->ack($envelope);

            if ($envelope->getMessage() instanceof SendToClient) {
                (self::getContainer()->get(SendToClientHandler::class))($envelope->getMessage());
            }
        }

        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
    }

    /**
     * Leaves out what the staff are told.
     *
     * @return list<TestEmail>
     */
    private function toClient(): array
    {
        return $this->mailer()->sentEmails()->whereTo('owner@mosi.example')->all();
    }

    private function last(Invoice $invoice): string
    {
        return self::getContainer()->get(ClientMail::class)->last($invoice)['detail'] ?? '';
    }

    private function failure(SendToClient $message, bool $willRetry): WorkerMessageFailedEvent
    {
        $event = new WorkerMessageFailedEvent(new Envelope($message, [new RedeliveryStamp(3)]), 'async', new \RuntimeException('down'));

        if ($willRetry) {
            $event->setForRetry();
        }

        return $event;
    }
}
