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
use SolidInvoice\ClientBundle\Repository\CreditRepository;
use SolidInvoice\ClientBundle\Test\Factory\ClientFactory;
use SolidInvoice\ClientBundle\Test\Factory\ContactFactory;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\CoreBundle\Entity\CompanyUser;
use SolidInvoice\CoreBundle\Entity\CustomField\CustomFieldValue;
use SolidInvoice\CoreBundle\Entity\Discount;
use SolidInvoice\CoreBundle\Enum\CustomFieldTarget;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\CoreBundle\Repository\CustomFieldRepository;
use SolidInvoice\FinanceBundle\Entity\AuditEvent;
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
use SolidInvoice\LicensingBundle\Message\Handler\SendToClientHandler;
use SolidInvoice\LicensingBundle\Message\SendToClient;
use SolidInvoice\LicensingBundle\Model\Statement;
use SolidInvoice\LicensingBundle\Report\ClientAccount;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Entity\PaymentMethod;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentFactory;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentMethodFactory;
use SolidInvoice\UserBundle\Entity\User;
use SolidInvoice\UserBundle\Test\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Zenstruck\Mailer\Test\InteractsWithMailer;
use function array_map;
use function date_default_timezone_get;
use function date_default_timezone_set;
use function iterator_to_array;
use function preg_match;
use function rawurldecode;
use function str_replace;

#[Group('functional')]
final class ClientStatementTest extends WebTestCase
{
    use EnsureApplicationInstalled;
    use InteractsWithMailer;

    private KernelBrowser $browser;

    private EntityManagerInterface $em;

    private Client $client;

    private PaymentMethod $bank;

    private User $mary;

    private User $john;

    private string $timeZone;

    protected function setUp(): void
    {
        // As on the real server
        $this->timeZone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        self::ensureKernelShutdown();
        $_SERVER['SOLIDINVOICE_SINGLE_OFFICE'] = '1';
        $_SERVER['SOLIDINVOICE_MAILER_DSN'] = 'failover(null://null)';
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->mary = $this->officer('Mary');
        $this->john = $this->officer('John');
        $this->client = ClientFactory::createOne(['company' => $this->company, 'currencyCode' => 'ZMW', 'name' => 'Mosi Lodge', 'archived' => null, 'officerId' => $this->mary->getId()]);
        $this->bank = $this->method('Bank transfer', 'office_bank');
        $this->browser->loginUser($this->mary);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['SOLIDINVOICE_SINGLE_OFFICE'], $_SERVER['SOLIDINVOICE_MAILER_DSN']);
        date_default_timezone_set($this->timeZone);
        parent::tearDown();
    }

    public function testItSaysWhatWasInvoicedPaidAndIsStillOwed(): void
    {
        $this->history();
        $account = $this->accounts('2026-02-01', '2026-03-31')['ZMW'];

        self::assertSame('60000', (string) $account['opening']);
        self::assertSame([
            ['2026-02-10', 'invoice', 'INV-2', '50000', '0', '110000'],
            // Late in the evening of the 28th in London is already the 1st in Lusaka.
            ['2026-03-01', 'payment', 'ZAM-RCT-2', '0', '80000', '30000'],
            ['2026-03-05', 'reversal', 'ZAM-REV-1', '0', '-80000', '110000'],
        ], array_map(static fn (array $line): array => [$line['date'], $line['kind'], $line['number'], (string) $line['charged'], (string) $line['paid'], (string) $line['balance']], $account['lines']));
        self::assertSame(['50000', '0', '110000'], [(string) $account['charged'], (string) $account['paid'], (string) $account['closing']]);

        // The same end, whatever day it starts on.
        self::assertSame('110000', (string) $this->accounts('2026-01-01', '2026-03-31')['ZMW']['closing']);
        self::assertSame('0', (string) $this->accounts('2026-01-01', '2026-01-31')['ZMW']['opening']);
    }

    public function testMoneyThatIsNotConfirmedIsMentionedOnly(): void
    {
        $this->history();
        $this->payment(25_000, null);
        $account = $this->accounts('2026-02-01', '2026-03-31')['ZMW'];

        self::assertSame(['110000', '25000'], [(string) $account['closing'], (string) $account['unconfirmed']]);
        $this->browser->request('GET', $this->page('2026-02-01', '2026-03-31'));
        self::assertSelectorTextContains('.page-body', '250.00, which we are still checking');
    }

    public function testDraftsCancelledInvoicesAndCreditDoNotCount(): void
    {
        foreach ([[InvoiceStatus::Draft, null], [InvoiceStatus::Cancelled, null], [InvoiceStatus::Archived, true]] as $number => [$status, $archived]) {
            $this->invoice('INV-X' . $number, '2026-01-05', 1_000, $status, $archived);
        }

        $this->payment(90_000, '2026-01-05 10:00', method: $this->method('Credit', 'credit'));
        $this->payment(4_000, '2026-01-06 10:00');
        $account = $this->accounts('2026-01-01', '2026-03-31')['ZMW'];

        self::assertCount(1, $account['lines']);
        // Paid without an invoice: the client is ahead.
        self::assertSame('-4000', (string) $account['closing']);
        $this->browser->request('GET', $this->page('2026-01-01', '2026-03-31'));
        self::assertSelectorTextContains('tfoot', 'Paid in advance');
    }

    public function testStaffAreWarnedWhenTheFiguresDoNotAgree(): void
    {
        $this->invoice('INV-1', '2026-01-05', 60_000);
        $this->browser->request('GET', $this->page('2026-01-01', '2026-03-31'));
        self::assertSelectorNotExists('.page-body .alert-warning');

        self::getContainer()->get(CreditRepository::class)->addCredit($this->client(), 500);
        $this->em->clear();
        $this->browser->request('GET', $this->page('2026-01-01', '2026-03-31'));
        self::assertSelectorTextContains('.page-body .alert-warning', 'does not agree');
    }

    public function testStaffOpenItFromTheClientAndChooseTheDays(): void
    {
        $this->history();
        $crawler = $this->browser->request('GET', '/clients/view/' . $this->id());
        $this->browser->click($crawler->selectLink('Statement')->link());
        self::assertResponseRedirects();
        $crawler = $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.page-body', 'INV-2');

        $this->browser->submit($crawler->filter('.page-body form')->selectButton('Show')->form(['from' => '2026-03-31', 'until' => '2026-02-01']));
        // Turned round is put right.
        self::assertResponseRedirects($this->page('2026-02-01', '2026-03-31'));
        $crawler = $this->browser->followRedirect();
        self::assertSelectorTextContains('tfoot', '1,100.00');
        self::assertSelectorTextContains('tbody tr:nth-child(2)', "10 Feb 2026 Invoice INV-2 ZMW\u{A0}500.00 ZMW\u{A0}1,100.00");
        self::assertSelectorTextContains('tbody tr:nth-child(3)', "01 Mar 2026 Payment: Bank transfer ZAM-RCT-2 ZMW\u{A0}800.00 ZMW\u{A0}300.00");
        $this->browser->click($crawler->selectLink('Download PDF')->link());
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');

        foreach (['2026-02-31', "2026-01-01' OR 1", ''] as $nonsense) {
            $this->browser->request('GET', '/licensing/statements/' . $this->id(), ['from' => $nonsense, 'until' => '2099-01-01']);
            self::assertResponseRedirects();
            self::assertStringNotContainsString('2099', (string) $this->browser->getResponse()->headers->get('Location'));
        }
    }

    public function testAnotherOfficerCanNeitherOpenNorSendIt(): void
    {
        $this->browser->loginUser($this->john);

        foreach ([['GET', $this->page('2026-01-01', '2026-03-31')], ['GET', $this->page('2026-01-01', '2026-03-31') . '.pdf'], ['POST', '/licensing/email/statement/' . $this->id()], ['POST', '/licensing/whatsapp/statement/' . $this->id()]] as [$method, $address]) {
            $this->em->clear();
            $this->browser->request($method, $address);
            self::assertResponseStatusCodeSame(404, $address);
        }
    }

    public function testItIsEmailedAsAPdf(): void
    {
        $this->history();
        $this->contact();
        $this->browser->request('GET', $this->page('2026-02-01', '2026-03-31'));
        $this->browser->submitForm('Email to the client');
        self::assertResponseRedirects($this->page('2026-02-01', '2026-03-31'));
        $this->work();

        $emails = $this->mailer()->sentEmails()->whereTo('owner@mosi.example');
        $emails->assertCount(1);
        $emails->first()->assertSubject('Your ZAMCOPS statement, 01 Feb 2026 to 31 Mar 2026')
            ->assertHtmlContains('1,100.00')
            ->assertTextContains('1,100.00')
            ->assertHasFile('zamcops-statement-2026-02-01-2026-03-31.pdf');

        $this->browser->followRedirect();
        self::assertSelectorTextContains('.page-body', 'Emailed to owner@mosi.example');
        self::assertSame(['from' => '2026-02-01', 'to' => 'owner@mosi.example', 'until' => '2026-03-31'], $this->event('client.emailed'));
    }

    public function testTheClientOpensItFromWhatsAppWithoutSigningIn(): void
    {
        $this->history();
        $this->contact();
        $other = ClientFactory::createOne(['company' => $this->company, 'currencyCode' => 'ZMW', 'name' => 'Kafue Tavern', 'archived' => null]);
        $this->browser->request('GET', $this->page('2026-02-01', '2026-03-31'));
        $this->browser->submitForm('Send on WhatsApp');
        $text = rawurldecode((string) $this->browser->getResponse()->headers->get('Location'));
        self::assertStringStartsWith('https://wa.me/260977123456?text=Hello Mosi Lodge', $text);
        self::assertStringContainsString('from 01 Feb 2026 to 31 Mar 2026', $text);
        self::assertSame(['from' => '2026-02-01', 'to' => '+260977123456', 'until' => '2026-03-31'], $this->event('client.whatsapp_opened'));
        self::assertSame(1, preg_match('#http://localhost(/document/statement/\S+)#', $text, $link));

        $this->browser->restart();
        $this->em->clear();
        $this->browser->request('GET', $link[1]);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));

        // The link opens this client and these days, and nothing else.
        foreach ([
            (string) preg_replace('/\?.*/', '', $link[1]),
            str_replace('2026-02-01', '2020-01-01', $link[1]),
            str_replace($this->id(), (string) $other->getId()?->toBase58(), $link[1]),
        ] as $address) {
            $this->browser->request('GET', $address);
            self::assertResponseStatusCodeSame(403, $address);
        }

        $this->browser->request('GET', $this->page('2026-02-01', '2026-03-31'));
        self::assertResponseRedirects('/login');
    }

    private function history(): void
    {
        $this->invoice('INV-1', '2026-01-05', 100_000);
        $this->receipt('ZAM-RCT-1', $this->payment(40_000, '2026-01-20 10:00'));
        $this->invoice('INV-2', '2026-02-10', 50_000);
        $cheque = $this->payment(80_000, '2026-02-28 23:00');
        $this->receipt('ZAM-RCT-2', $cheque);
        $this->em->persist(new Reversal('ZAM-REV-1', $cheque, null, BigInteger::of(80_000), 'ZMW', 'Bounced', 'r1', 'x', 'Test', 'y', 'Other', new DateTimeImmutable('2026-03-05 10:00')));
        // After the days that are asked for
        $this->invoice('INV-3', '2026-04-01', 7_000);
        $this->em->flush();
    }

    private function invoice(string $number, string $date, int $total, InvoiceStatus $status = InvoiceStatus::Pending, ?bool $archived = null): void
    {
        $invoice = InvoiceFactory::new(['company' => $this->company, 'client' => $this->client(), 'invoiceId' => $number, 'invoiceDate' => new DateTimeImmutable($date), 'status' => $status, 'archived' => $archived, 'paidDate' => null, 'discount' => new Discount(), 'due' => new DateTimeImmutable('+30 days')])
            ->afterInstantiate(static function (Invoice $invoice) use ($total): void {
                $invoice->addLine(new Line()->setDescription('Licence fee')->setQty(1)->setPrice($total));
            })
            ->create();
        $invoice->setBalance($invoice->getTotal());
        $this->em->flush();
    }

    private function payment(int $amount, ?string $confirmed, ?PaymentMethod $method = null): Payment
    {
        $payment = PaymentFactory::createOne(['company' => $this->company, 'client' => $this->client(), 'method' => $method ?? $this->bank, 'totalAmount' => $amount, 'currencyCode' => 'ZMW', 'status' => PaymentStatus::Captured, 'completed' => new DateTimeImmutable('2026-01-01')]);

        if (null !== $confirmed) {
            $this->em->persist(new PaymentVerification($payment, VerificationMethod::BankStatement, 'STMT', 'x', 'Test', new DateTimeImmutable($confirmed)));
            $this->em->flush();
        }

        return $payment;
    }

    private function receipt(string $number, Payment $payment): void
    {
        $this->em->persist(new Receipt($number, ReceiptType::Full, $payment, BigInteger::of(1), BigInteger::of(1), 'ZMW', 'x', 'Test', new DateTimeImmutable('2026-03-06')));
        $this->em->flush();
    }

    private function method(string $name, string $gateway): PaymentMethod
    {
        return PaymentMethodFactory::createOne(['company' => $this->company, 'name' => $name, 'gatewayName' => $gateway, 'factoryName' => 'offline', 'internal' => true, 'enabled' => true]);
    }

    private function officer(string $name): User
    {
        $user = UserFactory::createOne(['firstName' => $name, 'lastName' => 'Banda', 'totpSecret' => 'JBSWY3DPEHPK3PXP', 'enabled' => true, 'verified' => true, 'companies' => [$this->company]]);
        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
        $membership = $this->em->getRepository(CompanyUser::class)->findOneBy(['user' => $user->getId()]);
        self::assertInstanceOf(CompanyUser::class, $membership);
        $membership->setStaffRoles([StaffRole::Assessor]);
        $this->em->flush();

        return $user;
    }

    private function contact(): void
    {
        $contact = ContactFactory::createOne(['client' => $this->client, 'company' => $this->company, 'firstName' => 'Bupe', 'email' => 'owner@mosi.example']);
        $this->client->addContact($contact);
        $field = self::getContainer()->get(CustomFieldRepository::class)->findOneByTargetAndKey(CustomFieldTarget::CONTACT, 'mobile');
        self::assertNotNull($field);
        $value = new CustomFieldValue();
        $value->setField($field)->setTarget(CustomFieldTarget::CONTACT)->setTargetId($contact->getId())->setValue('0977 123 456')->setCompany($this->em->getReference(Company::class, $this->company->getId()));
        $this->em->persist($value);
        $this->em->flush();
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
     * @return array<string, scalar|null>
     */
    private function event(string $action): array
    {
        $event = $this->em->getRepository(AuditEvent::class)->findOneBy(['action' => $action, 'subjectType' => 'statement', 'subjectId' => $this->id()]);
        self::assertInstanceOf(AuditEvent::class, $event);
        $payload = $event->getPayload();
        ksort($payload);

        return $payload;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function accounts(string $from, string $until): array
    {
        return self::getContainer()->get(ClientAccount::class)->accounts(Statement::of($this->client(), new DateTimeImmutable('2026-06-01'), $from, $until));
    }

    private function client(): Client
    {
        $client = $this->em->find(Client::class, $this->client->getId());
        self::assertInstanceOf(Client::class, $client);

        return $client;
    }

    private function id(): string
    {
        return (string) $this->client->getId()?->toBase58();
    }

    private function page(string $from, string $until): string
    {
        return '/licensing/statements/' . $this->id() . '/' . $from . '/' . $until;
    }
}
