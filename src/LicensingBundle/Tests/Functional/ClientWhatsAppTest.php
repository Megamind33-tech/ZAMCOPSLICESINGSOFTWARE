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
use SolidInvoice\CoreBundle\Entity\CustomField\CustomFieldValue;
use SolidInvoice\CoreBundle\Enum\CustomFieldTarget;
use SolidInvoice\CoreBundle\Repository\CustomFieldRepository;
use SolidInvoice\FinanceBundle\Entity\AuditEvent;
use SolidInvoice\FinanceBundle\Enum\VerificationMethod;
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\FinanceBundle\Service\PaymentVerifier;
use SolidInvoice\FinanceBundle\Service\ReceiptIssuer;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\LicensingBundle\Entity\IssuedDocument;
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidInvoice\LicensingBundle\Service\ClientWhatsApp;
use SolidInvoice\LicensingBundle\Service\DocumentStorage;
use SolidInvoice\LicensingBundle\Service\LicensingWorkflow;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidInvoice\PaymentBundle\Event\PaymentCompleteEvent;
use SolidInvoice\PaymentBundle\Event\PaymentEvents;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentFactory;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentMethodFactory;
use SolidInvoice\UserBundle\Test\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use function preg_match;
use function preg_replace;
use function rawurldecode;
use function str_replace;

#[Group('functional')]
final class ClientWhatsAppTest extends WebTestCase
{
    use EnsureApplicationInstalled;

    private KernelBrowser $browser;

    private EntityManagerInterface $em;

    private Client $client;

    private Actor $clerk;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->browser->followRedirects(false);
        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->client = ClientFactory::createOne(['company' => $this->company, 'currencyCode' => 'ZMW', 'name' => 'Mosi Lodge', 'archived' => null]);
        $this->clerk = new Actor('u-clerk', 'Clerk');
        $this->browser->loginUser(UserFactory::createOne(['companies' => [$this->company], 'firstName' => 'Chanda', 'lastName' => 'Mwale']));
    }

    public function testNumbersAreWrittenTheWayWhatsAppWantsThem(): void
    {
        foreach (['0977 123 456', '260977123456', '+260-977-123456', '00260977123456', '977123456'] as $written) {
            self::assertSame('260977123456', ClientWhatsApp::normalise($written));
        }

        self::assertSame('27821234567', ClientWhatsApp::normalise('+27 82 123 4567'));

        // A landline, a number too short, a foreign one without its country code, and no number.
        foreach (['0211 229270', '+260 211 229270', '0977 123', '27821234567', 'ask at the desk', ''] as $written) {
            self::assertNull(ClientWhatsApp::normalise($written));
        }
    }

    public function testAnInvoiceOpensInWhatsAppWithThePaymentLink(): void
    {
        $this->contact('Bupe', 'mobile', '0977 123 456');
        PaymentMethodFactory::createOne(['company' => $this->company, 'factoryName' => 'lenco', 'internal' => false, 'enabled' => true, 'config' => ['api_token' => 'x', 'sandbox' => false]]);
        $invoice = $this->invoiced();

        $this->browser->request(Request::METHOD_GET, '/invoices/view/' . $invoice->getId()?->toBase58());
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[action*="/licensing/whatsapp/invoice/"][target="_blank"]');
        $this->browser->submitForm('Send on WhatsApp');

        $text = $this->opened('260977123456');
        self::assertStringContainsString('Hello Mosi Lodge', $text);
        self::assertStringContainsString((string) $invoice->getInvoiceId(), $text);
        self::assertStringContainsString('1,000.00', $text);
        self::assertStringContainsString('http://localhost/payments/create/' . $invoice->getUuid(), $text);

        $event = $this->em->getRepository(AuditEvent::class)->findOneBy(['action' => 'client.whatsapp_opened']);
        self::assertSame('+260977123456', $event?->getPayload()['to']);
        self::assertSame('Chanda Mwale', $event->getActorLabel());

        $this->browser->request(Request::METHOD_GET, '/invoices/view/' . $invoice->getId()?->toBase58());
        self::assertSelectorTextContains('body', 'WhatsApp was last opened for +260977123456 by Chanda Mwale');
    }

    public function testWithoutOnlinePaymentTheMessageLinksToTheInvoice(): void
    {
        $this->contact('Bupe', 'phone', '0977 123 456');
        $invoice = $this->invoiced();
        $this->browser->request(Request::METHOD_GET, '/invoices/view/' . $invoice->getId()?->toBase58());
        $this->browser->submitForm('Send on WhatsApp');

        self::assertStringContainsString('http://localhost/view/invoice/' . $invoice->getUuid(), $this->opened('260977123456'));
    }

    public function testAClientWithoutANumberIsExplained(): void
    {
        $this->contact('Bupe', 'phone', '0211 229270');
        $invoice = $this->invoiced();
        $this->browser->request(Request::METHOD_GET, '/invoices/view/' . $invoice->getId()?->toBase58());

        self::assertSelectorTextContains('body', 'the client needs a mobile number');
        self::assertSelectorNotExists('form[action*="/licensing/whatsapp/"]');
    }

    public function testOnlyTheClientsOwnNumbersCanBeOpened(): void
    {
        $this->contact('Bupe', 'mobile', '0977 123 456');
        $this->contact('Mutale', 'mobile', '0966 123 456');
        $invoice = $this->invoiced();
        $crawler = $this->browser->request(Request::METHOD_GET, '/invoices/view/' . $invoice->getId()?->toBase58());
        self::assertCount(2, $crawler->filter('select[name="to"] option'));
        $form = $crawler->selectButton('Send on WhatsApp')->form();

        $this->browser->request(Request::METHOD_POST, $form->getUri(), ['to' => '260955000000'] + $form->getPhpValues());
        self::assertResponseRedirects('/licensing/applications');

        $this->browser->request(Request::METHOD_POST, $form->getUri(), ['to' => '260966123456']);
        self::assertResponseRedirects('/licensing/applications');

        self::assertSame(0, $this->em->getRepository(AuditEvent::class)->count(['action' => 'client.whatsapp_opened']));

        $this->browser->request(Request::METHOD_POST, $form->getUri(), ['to' => '260966123456'] + $form->getPhpValues());
        $this->opened('260966123456');
    }

    public function testTheClientOpensTheReceiptWithoutSigningInUntilTheLinkExpires(): void
    {
        $this->contact('Bupe', 'mobile', '0977 123 456');
        $payment = $this->recordPayment($this->invoiced());
        self::getContainer()->get(PaymentVerifier::class)->verify($payment, VerificationMethod::BankStatement, 'STMT-1', $this->clerk);
        self::getContainer()->get(ReceiptIssuer::class)->issue($payment, $this->clerk);
        $document = $this->em->getRepository(IssuedDocument::class)->findOneBy([]);
        self::assertInstanceOf(IssuedDocument::class, $document);
        $pdf = self::getContainer()->get(DocumentStorage::class)->read($document);

        $this->browser->request(Request::METHOD_GET, '/licensing/payments/' . $payment->getId()?->toBase58());
        $this->browser->submitForm('Send on WhatsApp');
        $text = $this->opened('260977123456');
        self::assertStringContainsString($document->getNumber(), $text);
        self::assertStringNotContainsString($document->getVerificationCode(), $text);
        self::assertSame(1, preg_match('#http://localhost(/document/\S+)#', $text, $link));

        $this->browser->restart();
        $this->browser->request(Request::METHOD_GET, $link[1] . '&utm_source=whatsapp');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        self::assertSame($pdf, $this->browser->getResponse()->getContent());

        $path = '/document/' . $document->getId()?->toBase58();
        $refused = [
            $path,
            $path . '?_hash=x&_expiration=9999999999',
            (string) preg_replace('/_expiration=\d+/', '_expiration=9999999999', $link[1]),
            str_replace($path, '/document/1111111111111111111111', $link[1]),
        ];

        foreach ($refused as $url) {
            $this->browser->request(Request::METHOD_GET, $url);
            self::assertResponseStatusCodeSame(403);
            self::assertSelectorTextContains('body', 'This link no longer works');
        }
    }

    /**
     * @return string the message
     */
    private function opened(string $number): string
    {
        $location = (string) $this->browser->getResponse()->headers->get('Location');
        $start = 'https://wa.me/' . $number . '?text=';
        self::assertStringStartsWith($start, $location);

        return rawurldecode(str_replace($start, '', $location));
    }

    private function contact(string $name, string $field, string $phone): void
    {
        $contact = ContactFactory::createOne(['client' => $this->client, 'company' => $this->company, 'firstName' => $name, 'email' => $name . '@mosi.example']);
        $this->client->addContact($contact);
        $definition = self::getContainer()->get(CustomFieldRepository::class)->findOneByTargetAndKey(CustomFieldTarget::CONTACT, $field);
        self::assertNotNull($definition);
        $value = new CustomFieldValue();
        $value->setField($definition)->setTarget(CustomFieldTarget::CONTACT)->setTargetId($contact->getId())->setValue($phone)->setCompany($this->em->getReference(Company::class, $this->company->getId()));
        $this->em->persist($value);
        $this->em->flush();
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

    private function recordPayment(Invoice $invoice): Payment
    {
        $payment = PaymentFactory::createOne(['company' => $this->company, 'client' => $this->client, 'invoice' => $invoice, 'method' => PaymentMethodFactory::createOne(['company' => $this->company, 'name' => 'Bank transfer', 'gatewayName' => 'bank_transfer', 'factoryName' => 'offline', 'internal' => true, 'enabled' => true]), 'totalAmount' => (int) (string) $invoice->getBalance(), 'currencyCode' => 'ZMW', 'status' => PaymentStatus::Captured, 'completed' => new DateTimeImmutable()]);
        self::getContainer()->get(EventDispatcherInterface::class)->dispatch(new PaymentCompleteEvent($payment), PaymentEvents::PAYMENT_COMPLETE);

        return $payment;
    }
}
