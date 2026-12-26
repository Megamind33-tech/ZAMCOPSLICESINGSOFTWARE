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
use SolidInvoice\FinanceBundle\Entity\AuditEvent;
use SolidInvoice\FinanceBundle\Enum\VerificationMethod;
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\FinanceBundle\Service\PaymentAllocator;
use SolidInvoice\FinanceBundle\Service\PaymentVerifier;
use SolidInvoice\FinanceBundle\Service\ReceiptIssuer;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\InvoiceBundle\Email\InvoiceReminderEmail;
use SolidInvoice\InvoiceBundle\Email\ManualInvoiceReminderEmail;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Entity\ReminderType;
use SolidInvoice\LicensingBundle\Entity\IssuedDocument;
use SolidInvoice\LicensingBundle\Entity\Licence;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidInvoice\LicensingBundle\Message\Handler\IssueLicenceHandler;
use SolidInvoice\LicensingBundle\Message\Handler\SendToClientHandler;
use SolidInvoice\LicensingBundle\Message\IssueLicence;
use SolidInvoice\LicensingBundle\Message\SendToClient;
use SolidInvoice\LicensingBundle\Service\LicenceProgress;
use SolidInvoice\LicensingBundle\Service\LicensingWorkflow;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Entity\PaymentMethod;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidInvoice\PaymentBundle\Event\PaymentCompleteEvent;
use SolidInvoice\PaymentBundle\Event\PaymentEvents;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentFactory;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentMethodFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Zenstruck\Mailer\Test\InteractsWithMailer;
use Zenstruck\Mailer\Test\TestEmail;
use function array_slice;
use function count;
use function iterator_to_array;

#[Group('functional')]
final class AutomaticLicenceTest extends WebTestCase
{
    use EnsureApplicationInstalled;
    use InteractsWithMailer;

    private EntityManagerInterface $em;

    private Client $client;

    private Actor $clerk;

    private Actor $approver;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $_SERVER['SOLIDINVOICE_SINGLE_OFFICE'] = '1';
        $_SERVER['SOLIDINVOICE_MAILER_DSN'] = 'failover(null://null)';
        self::createClient();
        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->client = ClientFactory::createOne(['company' => $this->company, 'currencyCode' => 'ZMW', 'name' => 'Mosi Lodge', 'archived' => null]);
        $this->client->addContact(ContactFactory::createOne(['client' => $this->client, 'company' => $this->company, 'email' => 'owner@mosi.example']));
        $this->clerk = new Actor('u-clerk', 'Clerk');
        $this->approver = new Actor('u-approver', 'Grace Phiri');
        PaymentMethodFactory::createOne(['company' => $this->company, 'name' => 'Mobile money', 'gatewayName' => 'mobile-money', 'factoryName' => 'lenco', 'internal' => false, 'enabled' => true, 'config' => ['api_token' => 'x', 'sandbox' => false]]);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['SOLIDINVOICE_SINGLE_OFFICE'], $_SERVER['SOLIDINVOICE_MAILER_DSN']);
        parent::tearDown();
    }

    public function testTheInvoiceEmailUrgesPayingOnline(): void
    {
        $this->invoiced();
        $this->work();

        $email = $this->emails()[0];
        $email->assertHtmlContains('PAY ONLINE NOW')
            ->assertHtmlContains('less than 30 seconds')
            ->assertHtmlContains('Airtel Money')
            ->assertHtmlContains('Zamtel Money')
            ->assertHtmlContains('Your receipt and licence are emailed to you');
    }

    public function testAReminderCanBePaidFromToo(): void
    {
        $invoice = $this->invoiced()->getInvoice();
        $this->work();

        $mailer = self::getContainer()->get(MailerInterface::class);

        foreach ([new ManualInvoiceReminderEmail($invoice), new InvoiceReminderEmail($invoice, ReminderType::Overdue1)] as $reminder) {
            $mailer->send($reminder->from('office@zamcops.example'));
            $this->work();

            $emails = $this->emails();
            $emails[array_key_last($emails)]
                ->assertHtmlContains('PAY ONLINE NOW')
                ->assertHtmlContains('/payments/create/' . $invoice->getUuid())
                ->assertHtmlContains('Zamtel Money');
        }

        self::assertCount(3, $this->emails());
    }

    public function testTheOfficeSeesThatTheClientOpenedThePaymentLink(): void
    {
        $invoice = $this->invoiced()->getInvoice();
        $uuid = $invoice->getUuid();
        $id = $invoice->getId();

        $browser = self::getClient();
        $browser->request('GET', '/payments/create/' . $uuid);
        $browser->request('GET', '/payments/create/' . $uuid);

        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $invoice = $em->find(Invoice::class, $id);
        self::assertSame(2, $invoice?->getPayLinkOpens());
        self::assertNotNull($invoice->getPayLinkOpened());
    }

    public function testAVisitorCannotDeclareAnInvoicePaid(): void
    {
        $invoice = $this->invoiced()->getInvoice();
        $uuid = $invoice->getUuid();
        $id = $invoice->getId();
        $cash = PaymentMethodFactory::createOne(['company' => $this->company, 'name' => 'Pay at the till', 'gatewayName' => 'till-desk', 'factoryName' => 'offline', 'internal' => false, 'enabled' => true]);

        $browser = self::getClient();
        $crawler = $browser->request('GET', '/payments/create/' . $uuid);

        $token = $crawler->filter('input[name="payment[_token]"]');
        $browser->request('POST', '/payments/create/' . $uuid, ['payment' => ['payment_method' => (string) $cash->getId(), 'amount' => '1000', '_token' => $token->count() > 0 ? $token->attr('value') : 'csrf-token']], [], ['HTTP_ORIGIN' => 'http://localhost']);

        $connection = self::getContainer()->get('doctrine')->getConnection();
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM payments'), (string) $browser->getResponse()->getStatusCode());
    }

    public function testFullPaymentBringsTheReceiptAndTheLicence(): void
    {
        $application = $this->invoiced();
        $this->approve($application);
        $this->work();
        self::assertSame([], $this->licences());

        $payment = $this->pay($this->invoiceOf($application), 100_000);
        $this->work();
        self::assertSame([], $this->licences(), 'Recorded, but not confirmed');
        $before = count($this->emails());

        $this->confirm($payment);
        $this->work();

        [$receipt, $licence] = array_slice($this->emails(), $before);
        self::assertCount($before + 2, $this->emails());
        $receipt->assertSubjectContains('receipt')->assertHtmlContains('Your licence follows in an email of its own');
        $licence->assertSubjectContains('licence')->assertHasFile($this->licences()[0]->getNumber() . '.pdf');

        // The officer who approved it is named on it. The record says that the system made it.
        self::assertSame('Grace Phiri', $this->licences()[0]->getIssuedByLabel());
        self::assertSame('System', $this->em->getRepository(AuditEvent::class)->findOneBy(['action' => 'licence.issued'])?->getActorLabel());

        // Told twice, done once.
        $this->handle(new IssueLicence($application->getId(), $this->company->getId()));
        self::assertCount(1, $this->licences());
    }

    public function testPartPaymentBringsTheReceiptAndTheWayToTheLicence(): void
    {
        $application = $this->invoiced();
        $this->approve($application);
        $invoice = $this->invoiceOf($application);
        $this->work();
        $before = count($this->emails());

        $this->confirm($this->pay($invoice, 30_000));
        $this->work();
        self::assertSame([], $this->licences());
        self::assertCount($before + 1, $this->emails());
        $this->emails()[$before]->assertSubjectContains('part payment')
            ->assertHtmlContains('How to get your licence')
            ->assertHtmlContains('700.00')
            ->assertHtmlContains('/payments/create/' . $invoice->getUuid())
            ->assertHtmlContains('9130000041991')
            ->assertTextContains('700.00')
            ->assertTextContains('/payments/create/' . $invoice->getUuid());
        self::assertStringNotContainsString('&lt;', (string) $this->emails()[$before]->getHtmlBody());

        $this->confirm($this->pay($invoice, 70_000));
        $this->work();
        self::assertCount(1, $this->licences());
        self::assertCount($before + 3, $this->emails());
    }

    public function testWithoutApprovalPaymentDoesNotBringALicence(): void
    {
        $application = $this->invoiced();
        $this->work();
        $before = count($this->emails());
        $this->confirm($this->pay($this->invoiceOf($application), 100_000));
        $this->work();
        self::assertSame([], $this->licences());
        self::assertCount($before + 1, $this->emails());
        $this->emails()[$before]->assertHtmlContains('as soon as the last checks on your application are done');

        // Approval was all that was missing.
        $this->approve($application);
        $this->work();
        self::assertCount(1, $this->licences());
    }

    public function testARejectedApplicationIsPromisedNothing(): void
    {
        $application = $this->invoiced();
        self::getContainer()->get(LicensingWorkflow::class)->decide($application, false, 'Closed down', $this->approver);
        $this->confirm($this->pay($this->invoiceOf($application), 100_000));
        $this->work();

        self::assertSame([], $this->licences());
        self::assertNull(self::getContainer()->get(LicenceProgress::class)->next($this->invoiceOf($application)));
    }

    public function testMoneyThatWasRecordedWithoutAnInvoiceCountsOnceItIsUsedForIt(): void
    {
        $application = $this->invoiced();
        $this->approve($application);
        $payment = $this->pay(null, 100_000);
        $this->confirm($payment);
        $this->work();
        self::assertSame([], $this->licences());

        self::getContainer()->get(PaymentAllocator::class)->allocate($payment, $this->invoiceOf($application), BigInteger::of(100_000), $this->clerk, 'k1');
        $this->work();
        self::assertCount(1, $this->licences());
    }

    /**
     * @return list<Licence>
     */
    private function licences(): array
    {
        return $this->em->getRepository(Licence::class)->findAll();
    }

    /**
     * @return list<TestEmail>
     */
    private function emails(): array
    {
        return $this->mailer()->sentEmails()->whereTo('owner@mosi.example')->all();
    }

    private function invoiced(): LicenceApplication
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

        return $application;
    }

    private function approve(LicenceApplication $application): void
    {
        self::getContainer()->get(LicensingWorkflow::class)->decide($application, true, 'In order', $this->approver);
    }

    private function invoiceOf(LicenceApplication $application): Invoice
    {
        $invoice = $application->getInvoice();
        self::assertInstanceOf(Invoice::class, $invoice);

        return $invoice;
    }

    private function pay(?Invoice $invoice, int $amount): Payment
    {
        $method = $this->em->getRepository(PaymentMethod::class)->findOneBy(['gatewayName' => 'bank_transfer']);
        $payment = PaymentFactory::createOne(['company' => $this->company, 'client' => $this->client, 'method' => $method, 'totalAmount' => $amount, 'currencyCode' => 'ZMW', 'status' => PaymentStatus::Captured, 'completed' => new DateTimeImmutable()] + (null === $invoice ? [] : ['invoice' => $invoice]));

        if ($invoice instanceof Invoice) {
            self::getContainer()->get(EventDispatcherInterface::class)->dispatch(new PaymentCompleteEvent($payment), PaymentEvents::PAYMENT_COMPLETE);
        }

        return $payment;
    }

    private function confirm(Payment $payment): void
    {
        self::getContainer()->get(PaymentVerifier::class)->verify($payment, VerificationMethod::BankStatement, 'STMT-1', $this->clerk);
        self::getContainer()->get(ReceiptIssuer::class)->issue($payment, $this->clerk);
        self::assertNotEmpty($this->em->getRepository(IssuedDocument::class)->findAll());
    }

    /** Does what the background worker does, until there is nothing left to do. */
    private function work(): void
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        while ([] !== $envelopes = iterator_to_array($transport->get())) {
            foreach ($envelopes as $envelope) {
                $transport->ack($envelope);
                $this->handle($envelope->getMessage());
            }
        }
    }

    private function handle(object $message): void
    {
        match (true) {
            $message instanceof SendToClient => (self::getContainer()->get(SendToClientHandler::class))($message),
            $message instanceof IssueLicence => (self::getContainer()->get(IssueLicenceHandler::class))($message),
            default => null,
        };

        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
    }
}
