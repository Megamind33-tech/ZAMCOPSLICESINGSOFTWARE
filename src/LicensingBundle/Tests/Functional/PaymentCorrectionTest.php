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

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Test\Factory\ClientFactory;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\CompanyUser;
use SolidInvoice\CoreBundle\Entity\Discount;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\FinanceBundle\Entity\AuditEvent;
use SolidInvoice\FinanceBundle\Entity\Receipt;
use SolidInvoice\FinanceBundle\Entity\Reversal;
use SolidInvoice\FinanceBundle\Entity\ReversalRequest;
use SolidInvoice\FinanceBundle\Enum\ReversalRequestStatus;
use SolidInvoice\FinanceBundle\Service\InvoiceSettlement;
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
use SolidInvoice\UserBundle\Entity\User;
use SolidInvoice\UserBundle\Test\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use function array_values;

/**
 * Reversing a payment, and using one that was recorded without an invoice.
 */
#[Group('functional')]
final class PaymentCorrectionTest extends WebTestCase
{
    use EnsureApplicationInstalled;

    private KernelBrowser $browser;

    private EntityManagerInterface $em;

    private Client $client;

    private User $finance;

    private User $approver;

    private PaymentMethod $bank;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->finance = $this->person('Chanda', StaffRole::Finance, StaffRole::Approver);
        $this->approver = $this->person('Bwalya', StaffRole::Approver);
        $this->client = ClientFactory::createOne(['company' => $this->company, 'currencyCode' => 'USD', 'name' => 'Mosi Lodge', 'archived' => null]);
        $this->bank = PaymentMethodFactory::createOne(['company' => $this->company, 'name' => 'Bank transfer', 'gatewayName' => 'office_bank', 'factoryName' => 'offline', 'internal' => true, 'enabled' => true]);
        $this->browser->loginUser($this->finance);
    }

    public function testAConfirmedPaymentIsReversedOnceSomeoneElseApproves(): void
    {
        $payment = $this->onInvoice($this->invoice(), 25000);
        $this->confirm($payment);
        self::assertSame(InvoiceStatus::Paid, $this->fresh($payment)->getInvoice()?->getStatus());

        $this->ask($payment, 'The cheque bounced');
        self::assertSelectorTextContains('body', 'Waiting for someone else with the role Approver');
        self::assertSelectorNotExists('form[action$="/approve"]');

        // The person who asked has the role too, but may not approve.
        $request = $this->em->getRepository(ReversalRequest::class)->findOneBy([]);
        self::assertInstanceOf(ReversalRequest::class, $request);
        $this->browser->request(Request::METHOD_POST, '/licensing/reversals/' . $request->getId()?->toBase58() . '/approve', ['_token' => 'x']);
        self::assertSame(ReversalRequestStatus::Pending, $this->requestStatus());

        $this->browser->loginUser($this->approver);
        $this->browser->request(Request::METHOD_GET, '/dashboard');
        self::assertSelectorTextContains('body', 'Reversals to decide');
        $this->browser->request(Request::METHOD_GET, '/licensing/reversals');
        self::assertResponseIsSuccessful(substr($this->browser->getCrawler()->text(''), 0, 400));
        self::assertSelectorTextContains('body', 'The cheque bounced');
        $this->decide($payment, 'Approve the reversal');
        self::assertSelectorTextContains('body', 'The payment was reversed');

        $payment = $this->fresh($payment);
        self::assertSame(PaymentStatus::Refunded, $payment->getStatus());
        self::assertSame(InvoiceStatus::Pending, $payment->getInvoice()?->getStatus());
        self::assertSame('25000', (string) $payment->getInvoice()->getBalance());
        self::assertSame('25000', (string) $this->em->getRepository(Reversal::class)->findOneBy([])?->getAmount());
        self::assertSame([], $this->em->getRepository(Payment::class)->getTotalIncome());
        self::assertCount(1, $this->em->getRepository(Receipt::class)->findAll(), 'The receipt stays on record.');
        self::assertNotNull($this->em->getRepository(AuditEvent::class)->findOneBy(['action' => 'payment.reversal_approved']));

        // Both the payments and the invoice still open afterwards.
        foreach (['/payments/', '/invoices/view/' . $payment->getInvoice()->getId()?->toBase58()] as $page) {
            $this->browser->request(Request::METHOD_GET, $page);
            self::assertResponseIsSuccessful();
        }
    }

    public function testARefusedReversalChangesNothing(): void
    {
        $payment = $this->onInvoice($this->invoice(), 25000);
        $this->confirm($payment);
        $this->ask($payment, 'Not sure');
        $this->browser->loginUser($this->approver);
        $this->decide($payment, 'Refuse');

        self::assertSame(ReversalRequestStatus::Refused, $this->requestStatus());
        self::assertSame(PaymentStatus::Captured, $this->fresh($payment)->getStatus());
        self::assertSame(InvoiceStatus::Paid, $this->fresh($payment)->getInvoice()?->getStatus());
    }

    public function testAPaymentThatNeverArrivedIsCancelled(): void
    {
        $payment = $this->onInvoice($this->invoice(), 25000, new DateTimeImmutable('-90 days'));
        $this->ask($payment, 'Never arrived');
        $this->browser->loginUser($this->approver);
        $this->decide($payment, 'Approve the reversal');

        self::assertSame(PaymentStatus::Cancelled, $this->fresh($payment)->getStatus());
        self::assertSame(InvoiceStatus::Pending, $this->fresh($payment)->getInvoice()?->getStatus());
        self::assertCount(0, $this->em->getRepository(Reversal::class)->findAll());
    }

    public function testMoneyWithoutAnInvoiceIsRecordedUsedAndPartlyReversed(): void
    {
        $first = $this->invoice();
        $second = $this->invoice(10000);

        $crawler = $this->browser->request(Request::METHOD_GET, '/licensing/payments/new');
        self::assertResponseIsSuccessful();
        $values = ['record_payment' => [
            'client' => (string) $this->client->getId(),
            'amount' => '300.00',
            'method' => (string) $this->bank->getId(),
            'reference' => 'DEP-77',
            'paidAt' => new DateTimeImmutable('today')->format('Y-m-d'),
            '_token' => $crawler->filter('input[name="record_payment[_token]"]')->attr('value'),
        ]];
        $values['record_payment']['proofMatches'] = '1';
        $this->browser->request(Request::METHOD_POST, '/licensing/payments/new', $values, $this->slip('deposit DEP-77'));
        self::assertResponseRedirects(message: $this->browser->getCrawler()->filter('.invalid-feedback, .alert')->text(''));
        $payment = $this->em->getRepository(Payment::class)->findOneBy(['reference' => 'DEP-77']);
        self::assertInstanceOf(Payment::class, $payment);
        self::assertSame('30000', (string) $payment->getTotalAmount());

        // The same reference a second time, with another picture of the slip.
        $this->browser->request(Request::METHOD_POST, '/licensing/payments/new', $values, $this->slip('deposit DEP-77 again'));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->em->getRepository(Payment::class)->findAll());

        $this->confirm($payment);
        $this->browser->request(Request::METHOD_GET, '/licensing/payments');
        self::assertSelectorTextContains('body', 'Mosi Lodge');

        $this->useFor($payment, $first);
        self::assertSame(InvoiceStatus::Paid, $this->fresh($first)->getStatus());
        $this->useFor($payment, $second);
        self::assertSame('5000', (string) $this->fresh($second)->getBalance());
        self::assertSelectorTextNotContains('body', 'not used for an invoice yet');

        $this->browser->submitForm('Issue an updated receipt');
        $this->browser->followRedirect();
        self::assertSelectorTextNotContains('body', 'Issue an updated receipt');
        self::assertCount(2, $this->em->getRepository(Receipt::class)->findAll());

        $this->browser->request(Request::METHOD_GET, '/licensing/payments');
        self::assertSelectorTextNotContains('body', 'Mosi Lodge');

        // Only the part on the second invoice was wrong.
        $crawler = $this->browser->request(Request::METHOD_GET, $this->page($payment));
        $part = $crawler->filter('select[name="allocation"] option')->last()->attr('value');
        $this->browser->submitForm('Ask for a reversal', ['allocation' => $part, 'reason' => 'Wrong amount']);
        $this->browser->loginUser($this->approver);
        $this->decide($payment, 'Approve the reversal');

        self::assertSame(PaymentStatus::Captured, $this->fresh($payment)->getStatus());
        self::assertSame(InvoiceStatus::Paid, $this->fresh($first)->getStatus());
        self::assertSame('10000', (string) $this->fresh($second)->getBalance());
        $payments = $this->em->getRepository(Payment::class);
        self::assertSame('25000', (string) $payments->getTotalIncome()['USD']);
        self::assertSame('25000', (string) $payments->getPaymentsThisMonth()['USD']);
        self::assertSame('25000', (string) $payments->getTotalIncomeForClient($this->fresh($this->client)));
        self::assertSame('25000', (string) array_values($payments->getRevenueByMonthGrouped())[0]['USD']);
    }

    public function testMobileMoneySentToTheOfficeIsRecordedConfirmedAndReported(): void
    {
        $crawler = $this->browser->request(Request::METHOD_GET, '/licensing/payments/new');
        $method = $crawler->filter('select[name="record_payment[method]"] option')->reduce(static fn ($option): bool => 'Mobile money' === $option->text());
        self::assertCount(1, $method);
        $this->browser->request(Request::METHOD_POST, '/licensing/payments/new', ['record_payment' => [
            'client' => (string) $this->client->getId(),
            'amount' => '80.00',
            'method' => $method->attr('value'),
            'reference' => 'MP2612.0915.A1',
            'paidAt' => new DateTimeImmutable('today')->format('Y-m-d'),
            'proofMatches' => '1',
            '_token' => $crawler->filter('input[name="record_payment[_token]"]')->attr('value'),
        ]], $this->slip('mobile money message'));
        self::assertResponseRedirects();
        $payment = $this->em->getRepository(Payment::class)->findOneBy(['reference' => 'MP2612.0915.A1']);
        self::assertInstanceOf(Payment::class, $payment);

        $this->browser->request(Request::METHOD_GET, '/licensing/income');
        self::assertSelectorTextNotContains('.page-body', 'Mobile money');

        $this->confirm($payment);
        $this->browser->request(Request::METHOD_GET, '/licensing/income');
        self::assertSelectorTextContains('.page-body', 'Mobile money $80.00');
    }

    public function testNothingIsRecordedByHandWithoutAProofThatMatches(): void
    {
        $crawler = $this->browser->request(Request::METHOD_GET, '/licensing/payments/new');
        $values = ['record_payment' => [
            'client' => (string) $this->client->getId(),
            'amount' => '300.00',
            'method' => (string) $this->bank->getId(),
            'reference' => 'DEP-90',
            'paidAt' => new DateTimeImmutable('today')->format('Y-m-d'),
            'proofMatches' => '1',
            '_token' => $crawler->filter('input[name="record_payment[_token]"]')->attr('value'),
        ]];

        $this->browser->request(Request::METHOD_POST, '/licensing/payments/new', $values);
        self::assertSelectorTextContains('body', 'Attach the proof of payment');

        unset($values['record_payment']['proofMatches']);
        $this->browser->request(Request::METHOD_POST, '/licensing/payments/new', $values, $this->slip('slip'));
        self::assertSelectorTextContains('body', 'then tick this box');
        self::assertCount(0, $this->em->getRepository(Payment::class)->findAll());

        $values['record_payment']['proofMatches'] = '1';
        $this->browser->request(Request::METHOD_POST, '/licensing/payments/new', $values, $this->slip('slip'));
        self::assertResponseRedirects();
        $payment = $this->em->getRepository(Payment::class)->findOneBy(['reference' => 'DEP-90']);
        self::assertInstanceOf(Payment::class, $payment);

        $this->browser->request(Request::METHOD_GET, $this->page($payment));
        self::assertSelectorTextContains('body', 'Open proof of payment');
        $this->browser->request(Request::METHOD_GET, '/licensing/payments/' . $payment->getId()?->toBase58() . '/proof');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('content-type', 'application/pdf');
        self::assertSame("%PDF-1.4\nslip", $this->browser->getResponse()->getContent());

        // One slip cannot stand behind two payments.
        $values['record_payment']['reference'] = 'DEP-91';
        $this->browser->request(Request::METHOD_POST, '/licensing/payments/new', $values, $this->slip('slip'));
        self::assertSelectorTextContains('body', 'already the proof of another payment');
        self::assertCount(1, $this->em->getRepository(Payment::class)->findAll());
    }

    public function testOtherStaffCanDoNoneOfThis(): void
    {
        $payment = $this->onInvoice($this->invoice(), 25000);
        $this->browser->loginUser($this->person('Mutale', StaffRole::Assessor));
        $this->browser->request(Request::METHOD_GET, $this->page($payment));
        self::assertSelectorNotExists('textarea[name="reason"]');

        foreach (['allocate', 'receipt', 'reverse'] as $step) {
            $this->browser->request(Request::METHOD_POST, $this->page($payment) . '/' . $step);
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        }

        $this->browser->request(Request::METHOD_GET, '/licensing/payments/new');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    private function person(string $name, StaffRole ...$roles): User
    {
        $user = UserFactory::createOne(['companies' => [$this->company], 'firstName' => $name, 'lastName' => 'Mwale']);
        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $membership = $this->em->getRepository(CompanyUser::class)->findOneBy(['user' => $user->getId()]);
        self::assertInstanceOf(CompanyUser::class, $membership);
        $membership->setStaffRoles(array_values($roles));
        $this->em->flush();

        return $user;
    }

    private function invoice(int $total = 25000): Invoice
    {
        $invoice = InvoiceFactory::new(['company' => $this->company, 'status' => InvoiceStatus::Pending, 'client' => $this->client, 'paidDate' => null, 'due' => new DateTimeImmutable('+30 days'), 'discount' => new Discount(), 'archived' => null])
            ->afterInstantiate(static function (Invoice $invoice) use ($total): void {
                $invoice->addLine(new Line()->setDescription('Licence fee')->setQty(1)->setPrice($total));
            })
            ->create();
        $invoice->setBalance($invoice->getTotal());
        $this->em->flush();

        return $invoice;
    }

    private function onInvoice(Invoice $invoice, int $amount, DateTimeImmutable $completed = new DateTimeImmutable()): Payment
    {
        $payment = PaymentFactory::createOne(['company' => $this->company, 'client' => $this->client, 'invoice' => $invoice, 'method' => $this->bank, 'totalAmount' => $amount, 'currencyCode' => 'USD', 'status' => PaymentStatus::Captured, 'completed' => $completed]);
        self::getContainer()->get(InvoiceSettlement::class)->refresh($invoice);

        return $payment;
    }

    private function confirm(Payment $payment): void
    {
        $this->browser->request(Request::METHOD_GET, $this->page($payment));
        self::assertResponseIsSuccessful();
        $this->browser->submitForm('Confirm and issue receipt', ['confirm_payment[method]' => '0', 'confirm_payment[evidence]' => 'STMT-1']);
        $this->browser->followRedirect();
        self::assertSelectorTextContains('body', 'Payment confirmed');
    }

    private function ask(Payment $payment, string $reason): void
    {
        $this->browser->request(Request::METHOD_GET, $this->page($payment));
        self::assertResponseIsSuccessful();
        $this->browser->submitForm('Ask for a reversal', ['reason' => $reason]);
        $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', $reason);
    }

    private function decide(Payment $payment, string $button): void
    {
        $this->browser->request(Request::METHOD_GET, $this->page($payment));
        self::assertResponseIsSuccessful();
        $this->browser->submitForm($button);
        $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
    }

    private function useFor(Payment $payment, Invoice $invoice): void
    {
        $this->browser->request(Request::METHOD_GET, $this->page($payment));
        $this->browser->submitForm('Use for this invoice', ['invoice' => (string) $invoice->getId()?->toBase58()]);
        $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
    }

    private function page(Payment $payment): string
    {
        return '/licensing/payments/' . $payment->getId()?->toBase58();
    }

    private function requestStatus(): ?ReversalRequestStatus
    {
        $this->em->clear();

        return $this->em->getRepository(ReversalRequest::class)->findOneBy([])?->getStatus();
    }

    /**
     * @template T of Client|Invoice|Payment
     *
     * @param T $entity
     *
     * @return T
     */
    private function fresh(Client | Invoice | Payment $entity): Client | Invoice | Payment
    {
        $this->em->clear();
        $fresh = $this->em->find($entity::class, $entity->getId());
        self::assertInstanceOf($entity::class, $fresh);

        return $fresh;
    }

    /**
     * @return array{record_payment: array{proof: UploadedFile}}
     */
    private function slip(string $text): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'slip');
        file_put_contents($path, "%PDF-1.4\n" . $text);

        return ['record_payment' => ['proof' => new UploadedFile($path, 'slip.pdf', 'application/pdf', null, true)]];
    }
}
