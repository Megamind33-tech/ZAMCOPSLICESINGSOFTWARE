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
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Test\Factory\ClientFactory;
use SolidInvoice\ClientBundle\Test\Factory\ContactFactory;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidInvoice\LicensingBundle\Enum\ApplicationStatus;
use SolidInvoice\LicensingBundle\Message\Handler\SendToClientHandler;
use SolidInvoice\LicensingBundle\Message\SendToClient;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentMethodFactory;
use SolidInvoice\UserBundle\Test\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Zenstruck\Mailer\Test\InteractsWithMailer;
use function iterator_to_array;

/**
 * The officer who takes an application bills it there and then, or sends only an estimate.
 */
#[Group('functional')]
final class OfficerInvoiceTest extends WebTestCase
{
    use EnsureApplicationInstalled;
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
        // An officer with no other role than looking after their clients.
        $officer = UserFactory::createOne(['totpSecret' => 'JBSWY3DPEHPK3PXP', 'companies' => [$this->company]]);
        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->browser->loginUser($officer);
        PaymentMethodFactory::createOne(['company' => $this->company, 'name' => 'Mobile money', 'gatewayName' => 'mobile-money', 'factoryName' => 'lenco', 'internal' => false, 'enabled' => true, 'config' => ['api_token' => 'x', 'sandbox' => false]]);
        $this->type = new LicenceType('A', 'Lodge', 'ZMW', BigInteger::of(100_000), BigInteger::of(0), 12, 'room', true);
        $this->type->setCompany($this->em->getReference(Company::class, $this->company->getId()));
        $this->em->persist($this->type);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        unset($_SERVER['SOLIDINVOICE_SINGLE_OFFICE'], $_SERVER['SOLIDINVOICE_MAILER_DSN']);
        parent::tearDown();
    }

    public function testTheInvoiceIsMadeAndEmailedAtOnce(): void
    {
        $application = $this->record($this->client('owner@mosi.example'));
        $invoice = $this->invoiceOf($application);

        self::assertSame(ApplicationStatus::Approved, $application->getStatus());
        self::assertSame(InvoiceStatus::Pending, $invoice->getStatus());
        self::assertSelectorTextContains('body', 'on its way to the client');

        $sent = $this->mailer()->sentEmails()->whereTo('owner@mosi.example');
        $sent->assertCount(1);
        $sent->first()->assertHtmlContains('/payments/create/' . $invoice->getUuid());
    }

    public function testWithoutAnEmailAddressTheOfficerDownloadsIt(): void
    {
        $application = $this->record($this->client(null));

        self::assertSelectorTextContains('body', 'The client has no email address');
        $this->browser->clickLink('Download invoice');
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        self::assertSame(InvoiceStatus::Pending, $this->invoiceOf($application)->getStatus());
    }

    public function testAnEstimateComesFirstWhenTheClientAsksForOne(): void
    {
        $application = $this->record($this->client('owner@mosi.example'), ['estimate' => '1']);

        self::assertSame(ApplicationStatus::Submitted, $application->getStatus());
        self::assertNull($application->getInvoice());
        $this->mailer()->sentEmails()->whereTo('owner@mosi.example')->first()
            ->assertSubjectContains('estimate')
            ->assertHasFile('zamcops-estimate-' . strtolower($application->getNumber()) . '.pdf');

        $estimate = '/licensing/applications/' . $application->getId()?->toBase58() . '/estimate.pdf';
        $this->browser->request('GET', $estimate);
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');

        $this->browser->request('GET', '/licensing/applications/' . $application->getId()?->toBase58());
        $this->browser->submitForm('Create invoice and send');
        $this->browser->followRedirect();
        $application = $this->reload($application);
        self::assertSame('100000', (string) $this->invoiceOf($application)->getTotal()->toBigInteger());

        // The invoice says what is owed from now on.
        $this->browser->request('GET', $estimate);
        self::assertResponseRedirects('/invoices/view/' . $this->invoiceOf($this->reload($application))->getId() . '.pdf');
    }

    private function client(?string $email): Client
    {
        $client = ClientFactory::createOne(['company' => $this->company, 'currencyCode' => 'ZMW', 'name' => 'Mosi Lodge', 'archived' => null]);

        if (null !== $email) {
            $client->addContact(ContactFactory::createOne(['client' => $client, 'company' => $this->company, 'email' => $email]));
        }

        return $client;
    }

    /**
     * @param array<string, string> $extra
     */
    private function record(Client $client, array $extra = []): LicenceApplication
    {
        $token = $this->browser->request('GET', '/licensing/applications/new')->filter('input[name="application[_token]"]')->attr('value');
        $this->browser->request('POST', '/licensing/applications/new', ['application' => [
            'client' => (string) $client->getId(),
            'type' => (string) $this->type->getId(),
            'answers' => ['units' => '1', 'music_started' => '0'],
            '_token' => $token,
        ]] + $extra);
        self::assertResponseRedirects();
        // Before the next request, which empties the queue of the test.
        $this->work();
        $this->browser->followRedirect();
        $application = $this->em->getRepository(LicenceApplication::class)->findOneBy([]);
        self::assertInstanceOf(LicenceApplication::class, $application);

        return $application;
    }

    private function reload(LicenceApplication $application): LicenceApplication
    {
        $reloaded = $this->em->find(LicenceApplication::class, $application->getId());
        self::assertInstanceOf(LicenceApplication::class, $reloaded);

        return $reloaded;
    }

    private function invoiceOf(LicenceApplication $application): Invoice
    {
        $invoice = $application->getInvoice();
        self::assertInstanceOf(Invoice::class, $invoice);

        return $invoice;
    }

    /** Does what the background worker does. */
    private function work(): void
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        while ([] !== $envelopes = iterator_to_array($transport->get())) {
            foreach ($envelopes as $envelope) {
                $transport->ack($envelope);
                $message = $envelope->getMessage();

                if ($message instanceof SendToClient) {
                    (self::getContainer()->get(SendToClientHandler::class))($message);
                    self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
                }
            }
        }
    }
}
