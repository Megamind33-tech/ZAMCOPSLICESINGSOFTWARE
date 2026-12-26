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

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Test\Factory\ClientFactory;
use SolidInvoice\ClientBundle\Test\Factory\ContactFactory;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\Discount;
use SolidInvoice\FinanceBundle\Entity\ServiceCharge;
use SolidInvoice\FinanceBundle\Enum\ServiceChargeStatus;
use SolidInvoice\FinanceBundle\Lenco\LencoClient;
use SolidInvoice\FinanceBundle\Message\Handler\SendServiceChargesHandler;
use SolidInvoice\FinanceBundle\Message\SendServiceCharges;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Entity\Line;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\InvoiceBundle\Test\Factory\InvoiceFactory;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentMethodFactory;
use SolidInvoice\UserBundle\Test\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use function basename;
use function json_decode;
use function json_encode;
use function str_contains;

#[Group('functional')]
final class ServiceChargeTest extends WebTestCase
{
    use EnsureApplicationInstalled;

    private const string ACCOUNT = '11111111-2222-3333-4444-555555555555';

    private KernelBrowser $browser;

    private EntityManagerInterface $em;

    private Client $client;

    private Invoice $invoice;

    /** @var list<array<string, mixed>> the transfers Lenco was asked for */
    private array $sent = [];

    /** @var array<string, string> how Lenco says each transfer stands, by reference */
    private array $transfers = [];

    private string $answer = 'successful';

    private bool $sandbox = false;

    /** @var list<array<string, string>> */
    private array $moreAccounts = [];

    /** @var list<string> where each transfer was asked for */
    private array $urls = [];

    protected function tearDown(): void
    {
        unset($_SERVER['SOLIDINVOICE_SERVICE_CHARGE_TO']);
        parent::tearDown();
    }

    public function testTheShareOfAPaymentIsSentOnce(): void
    {
        $this->office();
        $payment = $this->paid();

        $this->check();
        $this->check();

        self::assertCount(1, $this->sent);
        self::assertSame(['accountId' => 'zmw-account', 'amount' => 52.52, 'reference' => 'SC-' . $payment->getReference(), 'narration' => 'Service charge', 'creditAccountId' => self::ACCOUNT], $this->sent[0]);
        self::assertSame(ServiceChargeStatus::Sent, $this->charge()->getStatus());
        // It is ZAMCOPS' money that is shared: the client has paid the invoice in full.
        self::assertSame(InvoiceStatus::Paid, $this->fresh($this->invoice)->getStatus());
    }

    public function testTheShareLeavesStraightAfterThePaymentThroughTheWorker(): void
    {
        $this->office();
        $payment = $this->paid();

        // The client's own request only queues it.
        self::assertSame([], $this->sent);

        // What the background worker does with it.
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        foreach ($transport->get() as $envelope) {
            $message = $envelope->getMessage();

            if ($message instanceof SendServiceCharges) {
                (self::getContainer()->get(SendServiceChargesHandler::class))($message);
            }
        }

        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());

        self::assertCount(1, $this->sent);
        self::assertSame('SC-' . $payment->getReference(), $this->sent[0]['reference']);
        self::assertSame(ServiceChargeStatus::Sent, $this->charge()->getStatus());

        // The regular check finds nothing left to send.
        $this->check();
        self::assertCount(1, $this->sent);
    }

    public function testTheChargeIsNotShownOnTheInvoice(): void
    {
        $this->office();
        $this->paid();
        $this->check();

        $this->browser->loginUser(UserFactory::createOne(['companies' => [$this->company], 'enabled' => true]));
        $this->browser->request(Request::METHOD_GET, '/invoices/view/' . $this->invoice->getId());

        self::assertResponseIsSuccessful();
        self::assertStringNotContainsStringIgnoringCase('service charge', (string) $this->browser->getResponse()->getContent());
        self::assertStringNotContainsString('52.52', (string) $this->browser->getResponse()->getContent());
    }

    public function testAnotherBusinessOnLencoIsPaidByItsTillNumber(): void
    {
        $this->office('lenco:0000123');
        $this->paid();
        $this->check();

        self::assertStringEndsWith('/transfers/lenco-merchant', $this->urls[0]);
        self::assertSame('0000123', $this->sent[0]['tillNumber']);
        self::assertArrayNotHasKey('creditAccountId', $this->sent[0]);
    }

    public function testWithTwoKwachaAccountsTheyAreListedAndNothingIsSent(): void
    {
        $this->moreAccounts = [['id' => 'second-account', 'currency' => 'ZMW']];
        $this->office();
        $this->paid();
        $this->check();

        self::assertSame([], $this->sent);
        self::assertStringContainsString('ZMW zmw-account', (string) $this->charge()->getMessage());
        self::assertStringContainsString('ZMW second-account', (string) $this->charge()->getMessage());
    }

    public function testNothingIsChargedWhileNoAccountIsNamed(): void
    {
        $this->office('');
        $this->paid();
        $this->check();

        self::assertSame([], $this->sent);
        self::assertSame([], $this->em->getRepository(ServiceCharge::class)->findAll());
    }

    public function testATestPaymentIsNotCharged(): void
    {
        $this->sandbox = true;
        $this->office();
        $this->paid();
        $this->check();

        self::assertSame([], $this->sent);
        self::assertSame([], $this->em->getRepository(ServiceCharge::class)->findAll());
    }

    public function testARefusedTransferIsTriedAgain(): void
    {
        $this->office('mobile:mtn:0961234567');
        $payment = $this->paid();
        $this->answer = 'refused';
        $this->check();

        self::assertSame(ServiceChargeStatus::Due, $this->charge()->getStatus());
        self::assertSame('Insufficient funds in account', $this->charge()->getMessage());

        $this->answer = 'successful';
        $this->check();

        self::assertSame(ServiceChargeStatus::Sent, $this->charge()->getStatus());
        self::assertSame(['SC-' . $payment->getReference(), 'SC-' . $payment->getReference()], [$this->sent[0]['reference'], $this->sent[1]['reference']]);
        self::assertSame(['0961234567', 'mtn'], [$this->sent[1]['phone'], $this->sent[1]['operator']]);
    }

    public function testWithoutAnAnswerLencoIsAskedBeforeAnythingIsSentAgain(): void
    {
        $this->office();
        $this->paid();
        $this->answer = 'timeout';
        $this->check();

        self::assertSame(ServiceChargeStatus::Due, $this->charge()->getStatus());

        self::assertSame('Lenco could not be reached.', $this->charge()->getMessage());

        // It did arrive; only the answer was lost.
        $this->check();

        self::assertCount(1, $this->sent);
        self::assertSame(ServiceChargeStatus::Sent, $this->charge()->getStatus());
    }

    public function testAFailedTransferIsSentAgainUnderANewReference(): void
    {
        $this->office();
        $payment = $this->paid();
        $this->answer = 'failed';
        $this->check();

        $this->answer = 'successful';
        $this->check();

        self::assertSame('SC-' . $payment->getReference() . '-2', $this->sent[1]['reference']);
        self::assertSame(ServiceChargeStatus::Sent, $this->charge()->getStatus());
    }

    private function office(string $to = 'lenco:' . self::ACCOUNT): void
    {
        $_SERVER['SOLIDINVOICE_SERVICE_CHARGE_TO'] = $to;

        self::ensureKernelShutdown();
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
        $this->em = self::getContainer()->get(EntityManagerInterface::class);

        $this->client = ClientFactory::createOne(['company' => $this->company, 'currencyCode' => 'ZMW', 'name' => 'Mosi Lodge', 'archived' => null]);
        ContactFactory::createOne(['client' => $this->client, 'company' => $this->company, 'email' => 'owner@mosi.example']);
        $this->invoice = $this->invoice($this->client, 150050);
        PaymentMethodFactory::createOne(['company' => $this->company, 'name' => 'Mobile money', 'gatewayName' => 'mobile-money', 'factoryName' => 'lenco', 'internal' => false, 'enabled' => true, 'config' => ['api_token' => 'token', 'sandbox' => $this->sandbox]]);

        $amount = '';
        self::getContainer()->set(LencoClient::class, new LencoClient(new MockHttpClient(function (string $verb, string $url, array $options) use (&$amount): MockResponse {
            $request = json_decode((string) ($options['body'] ?? ''), true) ?? [];

            if (str_contains($url, '/accounts')) {
                return $this->lenco(200, [['id' => 'usd-account', 'currency' => 'USD'], ['id' => 'zmw-account', 'currency' => 'ZMW'], ...$this->moreAccounts]);
            }

            if (str_contains($url, '/transfers/status/')) {
                $status = $this->transfers[basename($url)] ?? null;

                // As the live service answers for a reference it has never seen.
                return null === $status ? $this->lenco(400, null, 'Transfer was not found') : $this->lenco(200, ['status' => $status]);
            }

            if (str_contains($url, '/transfers/')) {
                $this->sent[] = $request;
                $this->urls[] = $url;

                if ('refused' === $this->answer) {
                    return $this->lenco(400, null, 'Insufficient funds in account');
                }

                if ('timeout' === $this->answer) {
                    $this->transfers[$request['reference']] = 'successful';

                    throw new TransportException('Connection timed out');
                }

                $this->transfers[$request['reference']] = $this->answer;

                return $this->lenco(200, ['status' => $this->answer, 'lencoReference' => '250001']);
            }

            $amount = isset($request['amount']) ? (string) $request['amount'] : $amount;

            return $this->lenco(200, ['reference' => $request['reference'] ?? basename($url), 'lencoReference' => '240720004', 'status' => 'successful', 'amount' => $amount, 'currency' => 'ZMW']);
        })));
    }

    private function lenco(int $code, mixed $data, string $message = ''): MockResponse
    {
        return new MockResponse((string) json_encode(['status' => 200 === $code, 'message' => $message, 'data' => $data]), ['http_code' => $code]);
    }

    private function paid(): Payment
    {
        $payment = $this->pay();
        $this->openStatus($payment);

        return $payment;
    }

    private function check(): void
    {
        $application = new Application(self::$kernel);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        self::assertSame(0, $tester->run(['command' => 'zamcops:mobile-money:check']), $tester->getDisplay());
        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
    }

    private function charge(): ServiceCharge
    {
        $charges = $this->em->getRepository(ServiceCharge::class)->findAll();
        self::assertCount(1, $charges);
        $this->em->refresh($charges[0]);

        return $charges[0];
    }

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
}
