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

namespace SolidInvoice\FinanceBundle\Tests\Functional;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Test\Factory\ClientFactory;
use SolidInvoice\ClientBundle\Test\Factory\ContactFactory;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\Discount;
use SolidInvoice\FinanceBundle\Entity\PaymentVerification;
use SolidInvoice\FinanceBundle\Entity\Receipt;
use SolidInvoice\FinanceBundle\Enum\ReceiptType;
use SolidInvoice\FinanceBundle\Enum\VerificationMethod;
use SolidInvoice\FinanceBundle\Lenco\LencoClient;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Entity\Line;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\InvoiceBundle\Test\Factory\InvoiceFactory;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Entity\PaymentMethod;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentFactory;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentMethodFactory;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use function basename;
use function hash;
use function hash_hmac;
use function json_decode;
use function json_encode;

#[Group('functional')]
final class MobileMoneyTest extends WebTestCase
{
    use EnsureApplicationInstalled;

    private const string TOKEN = 'secret-lenco-token';

    private KernelBrowser $browser;

    private EntityManagerInterface $em;

    private Client $client;

    private Invoice $invoice;

    private PaymentMethod $method;

    /** What Lenco says about the payment; null when it cannot be reached. */
    private ?string $lencoStatus = 'pay-offline';

    /** @var array<string, string|null> what Lenco reports differently */
    private array $lencoData = [];

    private int $lencoCode = 200;

    /** @var list<array{string, string, array<string, mixed>}> */
    private array $requests = [];

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
        $this->em = self::getContainer()->get(EntityManagerInterface::class);

        $this->client = ClientFactory::createOne(['company' => $this->company, 'currencyCode' => 'ZMW', 'name' => 'Mosi Lodge', 'archived' => null]);
        ContactFactory::createOne(['client' => $this->client, 'company' => $this->company, 'email' => 'owner@mosi.example']);
        $this->invoice = $this->invoice($this->client, 150050);
        $this->method = PaymentMethodFactory::createOne(['company' => $this->company, 'name' => 'Mobile money', 'gatewayName' => 'mobile-money', 'factoryName' => 'lenco', 'internal' => false, 'enabled' => true, 'config' => ['api_token' => self::TOKEN, 'sandbox' => false]]);

        $amount = '';
        self::getContainer()->set(LencoClient::class, new LencoClient(new MockHttpClient(function (string $verb, string $url, array $options) use (&$amount): MockResponse {
            $sent = json_decode((string) ($options['body'] ?? ''), true) ?? [];
            $this->requests[] = [$verb, $url, $sent];
            self::assertContains('Authorization: Bearer ' . self::TOKEN, $options['headers']);

            if (null === $this->lencoStatus) {
                throw new TransportException('Connection timed out');
            }

            $amount = isset($sent['amount']) ? (string) $sent['amount'] : $amount;

            return new MockResponse((string) json_encode(
                200 === $this->lencoCode
                    ? ['status' => true, 'message' => '', 'data' => $this->lencoData + ['reference' => $sent['reference'] ?? basename($url), 'lencoReference' => '240720004', 'status' => $this->lencoStatus, 'amount' => $amount, 'currency' => 'ZMW', 'reasonForFailure' => null]]
                    : ['status' => false, 'message' => 'Invalid mobile number', 'data' => null]
            ), ['http_code' => $this->lencoCode]);
        })));
    }

    public function testTheLinkInTheInvoiceTakesTheClientToMobileMoney(): void
    {
        $this->browser->request(Request::METHOD_GET, '/payments/create/' . $this->invoice->getUuid());
        self::assertResponseRedirects('/pay/' . $this->invoice->getUuid());
        $this->browser->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Mosi Lodge');
        self::assertInputValueSame('mobile_money[amount]', '1500.50');
    }

    public function testAPaymentCountsOnceLencoConfirmsItAndGetsItsReceipt(): void
    {
        $payment = $this->pay('+260 977 123 456');

        self::assertSame(['reference' => $payment->getReference(), 'amount' => 1500.5, 'phone' => '0977123456', 'operator' => 'airtel', 'country' => 'zm'], $this->requests[0][2]);
        self::assertSame('https://api.lenco.co/access/v2/collections/mobile-money', $this->requests[0][1]);
        self::assertSame(PaymentStatus::Pending, $this->fresh($payment)->getStatus());

        $this->openStatus($payment);
        self::assertSelectorTextContains('body', 'Check your phone');
        self::assertResponseHeaderSame('Refresh', '6');
        self::assertSame(InvoiceStatus::Pending, $this->fresh($this->invoice)->getStatus());
        self::assertSame([], $this->receipts());

        $this->lencoStatus = 'successful';
        $this->openStatus($payment);
        self::assertSelectorTextContains('body', 'We have received');
        self::assertResponseNotHasHeader('Refresh');
        self::assertSame(InvoiceStatus::Paid, $this->fresh($this->invoice)->getStatus());
        self::assertTrue($this->fresh($this->invoice)->getBalance()->isZero());

        $verification = $this->em->getRepository(PaymentVerification::class)->findOneBy(['payment' => $payment->getId()]);
        self::assertSame(VerificationMethod::GatewayConfirmed, $verification?->getMethod());
        self::assertSame('Lenco 240720004', $verification->getEvidenceReference());
        self::assertSame(ReceiptType::Full, $this->receipts()[0]->getType());
    }

    public function testARepeatedNotificationChangesNothing(): void
    {
        $payment = $this->pay();
        $this->lencoStatus = 'successful';

        foreach ([1, 2, 3] as $_) {
            $this->notify($payment);
            self::assertResponseIsSuccessful();
        }

        $this->openStatus($payment);
        self::assertCount(1, $this->receipts());
        self::assertCount(1, $this->em->getRepository(Payment::class)->findBy(['invoice' => $this->invoice->getId()]));
    }

    public function testANotificationIsNotProof(): void
    {
        $payment = $this->pay();

        // Signed and claiming success, but Lenco itself says that the client has not approved it.
        $this->notify($payment);
        self::assertResponseIsSuccessful();
        self::assertSame(PaymentStatus::Pending, $this->fresh($payment)->getStatus());

        $this->lencoStatus = 'successful';
        $this->notify($payment, 'wrong');
        self::assertResponseStatusCodeSame(401);
        self::assertSame(PaymentStatus::Pending, $this->fresh($payment)->getStatus());

        $this->notify($payment, '');
        self::assertResponseStatusCodeSame(401);
    }

    public function testNotificationsAboutOtherThingsAreAccepted(): void
    {
        $body = '{"event":"transfer.successful","data":{"reference":"something-else"}}';
        $this->browser->request(Request::METHOD_POST, '/lenco/webhook', server: ['HTTP_X_LENCO_SIGNATURE' => $this->sign($body)], content: $body);

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->requests);
    }

    public function testLencoIsAskedToRepeatANotificationThatCouldNotBeChecked(): void
    {
        $payment = $this->pay();
        $this->lencoStatus = null;
        $this->notify($payment);

        self::assertResponseStatusCodeSame(503);
        self::assertSame(PaymentStatus::Pending, $this->fresh($payment)->getStatus());
    }

    /**
     * @param array<string, string> $reported
     */
    #[DataProvider('differentPayments')]
    public function testAnythingButTheAskedPaymentIsNotCounted(array $reported): void
    {
        $payment = $this->pay();
        $this->lencoStatus = 'successful';
        $this->lencoData = $reported;
        $this->openStatus($payment);

        self::assertSame(PaymentStatus::Pending, $this->fresh($payment)->getStatus());
        self::assertSame(InvoiceStatus::Pending, $this->fresh($this->invoice)->getStatus());
        self::assertSame([], $this->receipts());
        self::assertStringContainsString('not what was asked for', (string) $this->fresh($payment)->getMessage());
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function differentPayments(): iterable
    {
        yield 'less money' => [['amount' => '1.00']];
        yield 'another currency' => [['currency' => 'MWK']];
        yield 'another payment' => [['reference' => 'somebody-elses']];
    }

    public function testADeclinedPaymentCanBeTriedAgain(): void
    {
        $payment = $this->pay();
        $this->lencoStatus = 'failed';
        $this->lencoData = ['reasonForFailure' => 'Not enough funds'];
        $this->openStatus($payment);

        self::assertSame(PaymentStatus::Failed, $this->fresh($payment)->getStatus());
        self::assertSelectorTextContains('body', 'Not enough funds');
        self::assertSelectorExists('a[href="/pay/' . $this->invoice->getUuid() . '"]');

        $this->lencoStatus = 'pay-offline';
        $this->lencoData = [];
        self::assertNotSame($payment->getReference(), $this->pay()->getReference());
    }

    public function testNobodyIsAskedTwiceWhileARequestIsWaiting(): void
    {
        $first = $this->pay();

        self::assertSame($first->getReference(), $this->pay()->getReference());
        self::assertCount(1, $this->requests);
    }

    public function testThePageCannotBeUsedToPesterPhones(): void
    {
        for ($i = 0; $i < 10; ++$i) {
            PaymentFactory::createOne(['company' => $this->company, 'client' => $this->client, 'invoice' => $this->invoice, 'method' => $this->method, 'status' => PaymentStatus::Failed, 'totalAmount' => 100, 'currencyCode' => 'ZMW', 'created' => new DateTimeImmutable()]);
        }

        $this->submit();
        self::assertSelectorTextContains('body', 'too many times');
        self::assertSame([], $this->requests);
    }

    public function testARefusedRequestSaysWhy(): void
    {
        $this->lencoCode = 400;
        $payment = $this->pay();

        self::assertSame(PaymentStatus::Failed, $this->fresh($payment)->getStatus());
        self::assertSame('Invalid mobile number', $this->fresh($payment)->getMessage());
    }

    public function testAPaymentWhoseRequestGotNoAnswerIsFoundLater(): void
    {
        $this->lencoStatus = null;
        $payment = $this->pay();
        self::assertSame(PaymentStatus::Pending, $this->fresh($payment)->getStatus());

        $this->lencoStatus = 'successful';
        $this->lencoData = ['amount' => '1500.50'];
        $application = new Application(self::$kernel);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        self::assertSame(0, $tester->run(['command' => 'zamcops:mobile-money:check']));

        self::assertSame(PaymentStatus::Captured, $this->fresh($payment)->getStatus());
        self::assertCount(1, $this->receipts());
    }

    public function testPartOfTheInvoiceCanBePaid(): void
    {
        $payment = $this->pay(amount: '500');
        $this->lencoStatus = 'successful';
        $this->openStatus($payment);

        self::assertSame('100050', (string) $this->fresh($this->invoice)->getBalance()->toBigInteger());
        self::assertSame(InvoiceStatus::Pending, $this->fresh($this->invoice)->getStatus());
        self::assertSame(ReceiptType::Partial, $this->receipts()[0]->getType());
    }

    #[DataProvider('wrongInput')]
    public function testWrongInputIsRefused(string $phone, string $amount, string $message): void
    {
        $this->submit($phone, $amount);

        self::assertSelectorTextContains('body', $message);
        self::assertSame([], $this->requests);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function wrongInput(): iterable
    {
        yield 'a landline' => ['0211 123 456', '100', 'Enter a Zambian mobile number'];
        yield 'another country' => ['+27 82 123 4567', '100', 'Enter a Zambian mobile number'];
        yield 'more than is owed' => ['0977123456', '1500.51', 'up to what is still to be paid'];
        yield 'nothing' => ['0977123456', '0', 'up to what is still to be paid'];
        yield 'less than nothing' => ['0977123456', '-5', 'up to what is still to be paid'];
    }

    public function testMoneyForAnInvoiceThatWasPaidMeanwhileBecomesCredit(): void
    {
        $payment = $this->pay();
        $this->fresh($this->invoice)->setStatus(InvoiceStatus::Paid);
        $this->em->flush();
        $this->lencoStatus = 'successful';
        $this->openStatus($payment);

        self::assertSelectorTextContains('body', 'your credit');
        self::assertSame(PaymentStatus::Captured, $this->fresh($payment)->getStatus());
        self::assertNotInstanceOf(Invoice::class, $this->fresh($payment)->getInvoice());
        self::assertSame('150050', (string) $this->fresh($this->client)->getCredit()->getValue()->toBigInteger());
        self::assertCount(1, $this->receipts());
    }

    public function testATestPaymentSettlesNothing(): void
    {
        $this->method->setConfig(['api_token' => self::TOKEN, 'sandbox' => true]);
        $this->em->flush();
        $payment = $this->pay();
        self::assertStringStartsWith('https://sandbox.lenco.co/', $this->requests[0][1]);

        $this->lencoStatus = 'successful';
        $this->openStatus($payment);

        self::assertSelectorTextContains('body', 'This was a test payment');
        self::assertSame(InvoiceStatus::Pending, $this->fresh($this->invoice)->getStatus());
        self::assertSame([], $this->receipts());
    }

    public function testCardsAreOfferedOnlyOnceThePublicKeyIsEntered(): void
    {
        $this->browser->request(Request::METHOD_GET, '/pay/' . $this->invoice->getUuid() . '?by=card');
        self::assertSelectorNotExists('input[name="card_payment[email]"]');
        self::assertSelectorTextNotContains('body', 'Card');
    }

    public function testACardPaymentCountsOnceLencoConfirmsIt(): void
    {
        $payment = $this->payByCard();

        // Writing it down asks nobody for money.
        self::assertSame([], $this->requests);
        self::assertSame(PaymentStatus::Pending, $payment->getStatus());

        $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        $page = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('https://pay.lenco.co/js/v1/inline.js', $page);
        self::assertStringContainsString('pub-card-key', $page);
        self::assertStringContainsString($payment->getReference() ?? '', $page);
        self::assertStringContainsString('"amount":1500.5', $page);
        self::assertStringNotContainsString(self::TOKEN, $page);

        // Lenco has not heard of it: the client has not typed a card yet.
        $this->lencoCode = 400;
        $this->openStatus($payment);
        self::assertSelectorTextContains('body', 'Waiting for the card payment');
        self::assertSame(InvoiceStatus::Pending, $this->fresh($this->invoice)->getStatus());

        $this->lencoCode = 200;
        $this->lencoStatus = 'successful';
        $this->lencoData = ['amount' => '1500.50'];
        $this->openStatus($payment);
        self::assertSame(PaymentStatus::Captured, $this->fresh($payment)->getStatus());
        self::assertSame(InvoiceStatus::Paid, $this->fresh($this->invoice)->getStatus());
        self::assertCount(1, $this->receipts());

        // The window does not open a second time for the same payment.
        $this->browser->request(Request::METHOD_GET, '/pay/card/' . $payment->getReference());
        self::assertResponseRedirects('http://localhost/pay/status/' . $payment->getReference());
    }

    public function testACardWindowLeftOpenDoesNotBlockMobileMoney(): void
    {
        $card = $this->payByCard();

        self::assertNotSame($card->getReference(), $this->pay()->getReference());
    }

    public function testACardAmountAlteredInTheBrowserIsNotCounted(): void
    {
        $payment = $this->payByCard();
        $this->lencoStatus = 'successful';
        $this->lencoData = ['amount' => '1.00'];
        $this->openStatus($payment);

        self::assertSame(PaymentStatus::Pending, $this->fresh($payment)->getStatus());
        self::assertSame(InvoiceStatus::Pending, $this->fresh($this->invoice)->getStatus());
        self::assertSame([], $this->receipts());
    }

    public function testTheTokenIsNotReadableInTheDatabase(): void
    {
        $row = $this->em->getConnection()->fetchAssociative('SELECT * FROM payment_methods WHERE factory = ?', ['lenco']);
        self::assertIsArray($row);
        self::assertStringNotContainsString(self::TOKEN, (string) json_encode($row));

        $this->em->clear();
        $method = $this->em->getRepository(PaymentMethod::class)->findOneBy(['factoryName' => 'lenco']);
        self::assertSame(['api_token' => self::TOKEN, 'sandbox' => false], $method?->getConfig());

        $method->setConfig(['api_token' => '', 'sandbox' => true]);
        self::assertSame(['api_token' => self::TOKEN, 'sandbox' => true], $method->getConfig(), 'An empty field keeps the saved token.');
    }

    /**
     * As it is in the database now: every request starts with a clean entity manager.
     *
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    private function fresh(object $entity): object
    {
        $fresh = $this->em->find($entity::class, $this->em->getClassMetadata($entity::class)->getFieldValue($entity, 'id'));
        self::assertInstanceOf($entity::class, $fresh);
        $this->em->refresh($fresh);

        return $fresh;
    }

    private function invoice(Client $client, int $total): Invoice
    {
        $invoice = InvoiceFactory::new([
            'company' => $this->company,
            'status' => InvoiceStatus::Pending,
            'client' => $client,
            'paidDate' => null,
            'due' => new \DateTimeImmutable('+30 days'),
            'discount' => new Discount(),
        ])
            ->afterInstantiate(static function (Invoice $invoice) use ($total): void {
                $invoice->addLine(new Line()->setQty(1)->setPrice($total));
            })
            ->create();

        $invoice->setBalance($invoice->getTotal());
        $this->em->flush();

        return $invoice;
    }

    private function payByCard(): Payment
    {
        $this->method->setConfig(['api_token' => self::TOKEN, 'public_key' => 'pub-card-key', 'sandbox' => false]);
        $this->em->flush();

        $this->browser->request(Request::METHOD_GET, '/pay/' . $this->invoice->getUuid() . '?by=card');
        self::assertResponseIsSuccessful();
        self::assertInputValueSame('card_payment[email]', 'owner@mosi.example');
        $this->browser->submitForm('Continue to card details');
        self::assertResponseRedirects();
        $payment = $this->em->getRepository(Payment::class)->findOneBy(['reference' => basename((string) $this->browser->getResponse()->headers->get('Location'))]);
        self::assertInstanceOf(Payment::class, $payment);

        return $payment;
    }

    private function submit(string $phone = '0977123456', string $amount = '1500.50'): void
    {
        $this->browser->request(Request::METHOD_GET, '/pay/' . $this->invoice->getUuid());
        self::assertResponseIsSuccessful();
        $this->browser->submitForm('Pay online now', ['mobile_money[network]' => 'airtel', 'mobile_money[phone]' => $phone, 'mobile_money[amount]' => $amount]);
    }

    private function pay(string $phone = '0977123456', string $amount = '1500.50'): Payment
    {
        $this->submit($phone, $amount);
        self::assertResponseRedirects();
        $payment = $this->em->getRepository(Payment::class)->findOneBy(['reference' => basename((string) $this->browser->getResponse()->headers->get('Location'))]);
        self::assertInstanceOf(Payment::class, $payment);

        return $payment;
    }

    private function openStatus(Payment $payment): void
    {
        $this->browser->request(Request::METHOD_GET, '/pay/status/' . $payment->getReference());
        self::assertResponseIsSuccessful();
    }

    private function notify(Payment $payment, ?string $signature = null): void
    {
        $body = (string) json_encode(['event' => 'collection.successful', 'data' => ['reference' => $payment->getReference(), 'status' => 'successful', 'amount' => '1500.50']]);
        $this->browser->request(Request::METHOD_POST, '/lenco/webhook', server: ['HTTP_X_LENCO_SIGNATURE' => $signature ?? $this->sign($body)], content: $body);
    }

    private function sign(string $body): string
    {
        return hash_hmac('sha512', $body, hash('sha256', self::TOKEN));
    }

    /**
     * @return list<Receipt>
     */
    private function receipts(): array
    {
        return $this->em->getRepository(Receipt::class)->findBy([], ['id' => 'ASC']);
    }
}
