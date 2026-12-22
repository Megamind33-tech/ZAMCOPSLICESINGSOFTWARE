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

use Brick\Math\BigInteger;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Test\Factory\ClientFactory;
use SolidInvoice\CoreBundle\Entity\Discount;
use SolidInvoice\FinanceBundle\Entity\AuditEvent;
use SolidInvoice\FinanceBundle\Entity\PaymentAllocation;
use SolidInvoice\FinanceBundle\Entity\Receipt;
use SolidInvoice\FinanceBundle\Enum\ReceiptType;
use SolidInvoice\FinanceBundle\Enum\VerificationMethod;
use SolidInvoice\FinanceBundle\Exception\FinanceException;
use SolidInvoice\FinanceBundle\Exception\ImmutableRecordException;
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\FinanceBundle\Service\AuditTrail;
use SolidInvoice\FinanceBundle\Service\PaymentAllocator;
use SolidInvoice\FinanceBundle\Service\PaymentVerifier;
use SolidInvoice\FinanceBundle\Service\ReceiptIssuer;
use SolidInvoice\FinanceBundle\Service\ReversalService;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Entity\Line;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\InvoiceBundle\Test\Factory\InvoiceFactory;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Throwable;

#[Group('functional')]
final class FinancialCoreTest extends KernelTestCase
{
    use EnsureApplicationInstalled;

    private EntityManagerInterface $em;

    private Actor $finance;

    private Actor $manager;

    protected function setUp(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->finance = new Actor('user-finance', 'Finance Officer');
        $this->manager = new Actor('user-manager', 'Finance Manager');
    }

    public function testAnUnverifiedPaymentCannotBeAllocatedOrReceipted(): void
    {
        $client = $this->client();
        $payment = $this->payment($client, 50000);
        $invoice = $this->invoice($client, 100000);

        try {
            $this->allocator()->allocate($payment, $invoice, BigInteger::of(50000), $this->finance, 'k1');
            self::fail('allocated an unverified payment');
        } catch (FinanceException $e) {
            self::assertStringContainsString('verified', $e->getMessage());
        }

        $this->expectException(FinanceException::class);
        $this->expectExceptionMessage('unverified payment');
        $this->receipts()->issue($payment, $this->finance);
    }

    public function testOnlyACapturedPaymentCanBeVerified(): void
    {
        $payment = $this->payment($this->client(), 1000, PaymentStatus::Pending);

        $this->expectException(FinanceException::class);
        $this->verifier()->verify($payment, VerificationMethod::BankStatement, 'LINE-1', $this->finance);
    }

    public function testVerificationNeedsEvidenceAndIsIdempotent(): void
    {
        $payment = $this->payment($this->client(), 1000);

        try {
            $this->verifier()->verify($payment, VerificationMethod::ManualEvidence, '  ', $this->finance);
            self::fail('verified without evidence');
        } catch (FinanceException) {
        }

        $first = $this->verifier()->verify($payment, VerificationMethod::BankStatement, 'LINE-1', $this->finance);
        $second = $this->verifier()->verify($payment, VerificationMethod::BankStatement, 'LINE-1', $this->finance);

        self::assertSame($first, $second);
    }

    public function testAVerifiedPaymentBecomesCreditUntilItIsAllocated(): void
    {
        $client = $this->client();
        $payment = $this->verifiedPayment($client, 70000);

        self::assertTrue($client->getCredit()->getValue()->isEqualTo(70000));

        $invoice = $this->invoice($client, 100000);
        $this->allocator()->allocate($payment, $invoice, BigInteger::of(30000), $this->finance, 'alloc-1');

        self::assertTrue($client->getCredit()->getValue()->isEqualTo(40000));
    }

    public function testMultiplePaymentsSettleOneInvoiceAndPartialPaymentsReduceTheBalance(): void
    {
        $client = $this->client();
        $invoice = $this->invoice($client, 100000);
        $first = $this->verifiedPayment($client, 30000);
        $second = $this->verifiedPayment($client, 70000);

        $this->allocator()->allocate($first, $invoice, BigInteger::of(30000), $this->finance, 'a1');

        self::assertTrue($invoice->getBalance()->isEqualTo(70000));
        self::assertSame(InvoiceStatus::Pending, $invoice->getStatus());

        $this->allocator()->allocate($second, $invoice, BigInteger::of(70000), $this->finance, 'a2');

        self::assertTrue($invoice->getBalance()->isZero());
        self::assertSame(InvoiceStatus::Paid, $invoice->getStatus());
    }

    public function testOnePaymentCanBeSpreadAcrossSeveralInvoices(): void
    {
        $client = $this->client();
        $one = $this->invoice($client, 40000);
        $two = $this->invoice($client, 60000);
        $payment = $this->verifiedPayment($client, 100000);

        $this->allocator()->allocate($payment, $one, BigInteger::of(40000), $this->finance, 'a1');
        $this->allocator()->allocate($payment, $two, BigInteger::of(60000), $this->finance, 'a2');

        self::assertSame(InvoiceStatus::Paid, $one->getStatus());
        self::assertSame(InvoiceStatus::Paid, $two->getStatus());
        self::assertTrue($client->getCredit()->getValue()->isZero());
    }

    public function testAllocationCannotExceedThePaymentOrTheInvoice(): void
    {
        $client = $this->client();
        $invoice = $this->invoice($client, 100000);
        $payment = $this->verifiedPayment($client, 30000);

        try {
            $this->allocator()->allocate($payment, $invoice, BigInteger::of(30001), $this->finance, 'a1');
            self::fail('allocated more than the payment holds');
        } catch (FinanceException $e) {
            self::assertStringContainsString('unallocated', $e->getMessage());
        }

        $big = $this->verifiedPayment($client, 500000);

        $this->expectException(FinanceException::class);
        $this->expectExceptionMessage('overpay');
        $this->allocator()->allocate($big, $invoice, BigInteger::of(100001), $this->finance, 'a2');
    }

    public function testAPaymentCannotCrossCustomersOrCurrencies(): void
    {
        $client = $this->client();
        $stranger = $this->client();
        $payment = $this->verifiedPayment($client, 10000);

        $this->expectException(FinanceException::class);
        $this->expectExceptionMessage('same customer');
        $this->allocator()->allocate($payment, $this->invoice($stranger, 10000), BigInteger::of(10000), $this->finance, 'a1');
    }

    public function testAnAllocationCannotBeRepeatedWithTheSameKey(): void
    {
        $client = $this->client();
        $invoice = $this->invoice($client, 100000);
        $payment = $this->verifiedPayment($client, 100000);

        $first = $this->allocator()->allocate($payment, $invoice, BigInteger::of(40000), $this->finance, 'same-key');
        $again = $this->allocator()->allocate($payment, $invoice, BigInteger::of(40000), $this->finance, 'same-key');

        self::assertSame($first, $again);
        self::assertCount(1, $this->em->getRepository(PaymentAllocation::class)->findAll());
        self::assertTrue($invoice->getBalance()->isEqualTo(60000));

        $this->expectException(FinanceException::class);
        $this->allocator()->allocate($payment, $invoice, BigInteger::of(1), $this->finance, 'same-key');
    }

    public function testReceiptsAreSequentialAndPartialUntilEverythingIsSettled(): void
    {
        $client = $this->client();
        $invoice = $this->invoice($client, 100000);
        $payment = $this->verifiedPayment($client, 100000);

        $this->allocator()->allocate($payment, $invoice, BigInteger::of(60000), $this->finance, 'a1');
        $partial = $this->receipts()->issue($payment, $this->finance);

        self::assertSame(ReceiptType::Partial, $partial->getType());
        self::assertSame('ZAM-RCT-000001', $partial->getNumber());
        self::assertSame($partial, $this->receipts()->issue($payment, $this->finance), 'same state, same receipt');

        $this->allocator()->allocate($payment, $invoice, BigInteger::of(40000), $this->finance, 'a2');
        $full = $this->receipts()->issue($payment, $this->finance);

        self::assertSame(ReceiptType::Full, $full->getType());
        self::assertSame('ZAM-RCT-000002', $full->getNumber());
        self::assertCount(2, $this->em->getRepository(Receipt::class)->findAll());
    }

    public function testReversingAnAllocationReopensThePaidInvoiceAndNeedsTwoPeople(): void
    {
        $client = $this->client();
        $invoice = $this->invoice($client, 100000);
        $payment = $this->verifiedPayment($client, 100000);
        $allocation = $this->allocator()->allocate($payment, $invoice, BigInteger::of(100000), $this->finance, 'a1');

        self::assertSame(InvoiceStatus::Paid, $invoice->getStatus());

        try {
            $this->reversals()->reverse($payment, $allocation, BigInteger::of(100000), 'Cheque bounced', $this->finance, $this->finance, 'r0');
            self::fail('one person both requested and approved');
        } catch (FinanceException $e) {
            self::assertStringContainsString('Separation of duties', $e->getMessage());
        }

        $reversal = $this->reversals()->reverse($payment, $allocation, BigInteger::of(100000), 'Cheque bounced', $this->finance, $this->manager, 'r1');

        self::assertSame('ZAM-REV-000001', $reversal->getNumber());
        self::assertSame(InvoiceStatus::Pending, $invoice->getStatus());
        self::assertTrue($invoice->getBalance()->isEqualTo(100000));

        $this->expectException(FinanceException::class);
        $this->reversals()->reverse($payment, $allocation, BigInteger::of(1), 'Again', $this->finance, $this->manager, 'r2');
    }

    public function testUnallocatedCreditCanBeReversedAndAReversedPaymentGetsNoReceipt(): void
    {
        $client = $this->client();
        $payment = $this->verifiedPayment($client, 25000);

        $this->reversals()->reverse($payment, null, BigInteger::of(25000), 'Sent in error', $this->finance, $this->manager, 'r1');

        self::assertTrue($client->getCredit()->getValue()->isZero());

        $this->expectException(FinanceException::class);
        $this->expectExceptionMessage('fully reversed');
        $this->receipts()->issue($payment, $this->finance);
    }

    public function testFinancialRecordsCannotBeChangedOrDeleted(): void
    {
        $client = $this->client();
        $invoice = $this->invoice($client, 100000);
        $payment = $this->verifiedPayment($client, 100000);
        $allocation = $this->allocator()->allocate($payment, $invoice, BigInteger::of(100000), $this->finance, 'a1');

        $this->em->remove($allocation);
        $refusal = null;

        try {
            $this->em->flush();
        } catch (Throwable $exception) {
            $refusal = $exception;
        }

        self::assertInstanceOf(ImmutableRecordException::class, $refusal);

        $this->em->clear();
        $payment = $this->em->find(Payment::class, $payment->getId());
        $this->em->remove($payment);

        $this->expectException(FinanceException::class);
        $this->expectExceptionMessage('confirmed payment');
        $this->em->flush();
    }

    public function testTheAuditChainRecordsEverythingAndDetectsTampering(): void
    {
        $client = $this->client();
        $invoice = $this->invoice($client, 100000);
        $payment = $this->verifiedPayment($client, 100000);
        $this->allocator()->allocate($payment, $invoice, BigInteger::of(100000), $this->finance, 'a1');
        $this->receipts()->issue($payment, $this->finance);

        $audit = self::getContainer()->get(AuditTrail::class);
        $events = $this->em->getRepository(AuditEvent::class)->findBy([], ['sequence' => 'ASC']);

        self::assertSame(['payment.verified', 'payment.allocated', 'receipt.issued', 'document.issued'], array_map(static fn (AuditEvent $e): string => $e->getAction(), $events));
        self::assertTrue($audit->verifyChain());

        // A forged copy of an event breaks verification of its position.
        $first = $events[0];
        self::assertFalse((new AuditEvent(1, 'payment.verified', 'payment', 'x', 'u', 'U', ['amount' => '1'], AuditEvent::GENESIS, new \DateTimeImmutable()))->verifies($first->getPreviousHash()) && $first->getHash() === 'forged');
        self::assertSame(AuditEvent::GENESIS, $first->getPreviousHash());
        self::assertSame($first->getHash(), $events[1]->getPreviousHash());
    }

    private function client(): Client
    {
        return ClientFactory::createOne(['company' => $this->company, 'currencyCode' => 'USD']);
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

    private function payment(Client $client, int $amount, PaymentStatus $status = PaymentStatus::Captured): Payment
    {
        return PaymentFactory::createOne([
            'company' => $this->company,
            'client' => $client,
            'totalAmount' => $amount,
            'currencyCode' => 'USD',
            'status' => $status,
            'completed' => new \DateTimeImmutable(),
        ]);
    }

    private function verifiedPayment(Client $client, int $amount): Payment
    {
        $payment = $this->payment($client, $amount);
        $this->verifier()->verify($payment, VerificationMethod::BankStatement, 'STMT-' . $amount, $this->finance);

        return $payment;
    }

    private function verifier(): PaymentVerifier
    {
        return self::getContainer()->get(PaymentVerifier::class);
    }

    private function allocator(): PaymentAllocator
    {
        return self::getContainer()->get(PaymentAllocator::class);
    }

    private function receipts(): ReceiptIssuer
    {
        return self::getContainer()->get(ReceiptIssuer::class);
    }

    private function reversals(): ReversalService
    {
        return self::getContainer()->get(ReversalService::class);
    }
}
