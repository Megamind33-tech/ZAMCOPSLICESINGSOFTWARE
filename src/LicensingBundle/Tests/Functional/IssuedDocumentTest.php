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
use ReflectionProperty;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Test\Factory\ClientFactory;
use SolidInvoice\CoreBundle\Test\Factory\CompanyFactory;
use SolidInvoice\FinanceBundle\Entity\Receipt;
use SolidInvoice\FinanceBundle\Enum\ReceiptType;
use SolidInvoice\FinanceBundle\Enum\VerificationMethod;
use SolidInvoice\FinanceBundle\Exception\ImmutableRecordException;
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\FinanceBundle\Service\AuditTrail;
use SolidInvoice\FinanceBundle\Service\PaymentAllocator;
use SolidInvoice\FinanceBundle\Service\PaymentVerifier;
use SolidInvoice\FinanceBundle\Service\ReceiptIssuer;
use SolidInvoice\FinanceBundle\Service\ReversalService;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\LicensingBundle\Entity\IssuedDocument;
use SolidInvoice\LicensingBundle\Entity\Licence;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidInvoice\LicensingBundle\Enum\DocumentKind;
use SolidInvoice\LicensingBundle\Enum\LicenceStatus;
use SolidInvoice\LicensingBundle\Enum\VerificationStatus;
use SolidInvoice\LicensingBundle\Exception\LicensingException;
use SolidInvoice\LicensingBundle\Service\DocumentPdf;
use SolidInvoice\LicensingBundle\Service\DocumentRenderer;
use SolidInvoice\LicensingBundle\Service\DocumentStorage;
use SolidInvoice\LicensingBundle\Service\DocumentTemplates;
use SolidInvoice\LicensingBundle\Service\DocumentValues;
use SolidInvoice\LicensingBundle\Service\DocumentVerifier;
use SolidInvoice\LicensingBundle\Service\LicensingWorkflow;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentFactory;
use SolidInvoice\UserBundle\Test\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Throwable;
use function chunk_split;
use function hash;
use function preg_match_all;
use function strtoupper;

#[Group('functional')]
final class IssuedDocumentTest extends WebTestCase
{
    use EnsureApplicationInstalled;

    private EntityManagerInterface $em;

    private Actor $clerk;

    private Actor $assessor;

    private Actor $approver;

    protected function setUp(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->clerk = new Actor('u-clerk', 'Clerk');
        $this->assessor = new Actor('u-assessor', 'Assessor');
        $this->approver = new Actor('u-approver', 'Approver');
    }

    public function testIssuingALicenceFilesItsPdfWithTheTemplateVersion(): void
    {
        self::getContainer()->get(DocumentTemplates::class)->publish(DocumentKind::Licence, ['title' => 'BROADCAST LICENCE'], $this->clerk);

        $licence = $this->licence();
        $document = $this->documentOf($licence);
        $pdf = self::getContainer()->get(DocumentStorage::class)->read($document);

        self::assertStringStartsWith('%PDF', $pdf);
        self::assertSame(hash('sha256', $pdf), $document->getSha256());
        self::assertSame(1, $document->getTemplateVersion());
        self::assertSame($licence->getNumber(), $document->getNumber());
        self::assertTrue(self::getContainer()->get(AuditTrail::class)->verifyChain());
    }

    public function testTheLicenceCoversTheUnitsThatWereVerifiedNotTheOnesDeclared(): void
    {
        $licence = $this->licence(declared: 2, verified: 7);

        self::assertSame(7, $licence->getUnits());
        self::assertSame('7', $this->documentOf($licence)->getFacts()['units']);
    }

    public function testAnAlteredFileIsNotServed(): void
    {
        $document = $this->documentOf($this->licence());
        new Filesystem()->dumpFile($this->pathOf($document), '%PDF forged');

        $this->expectException(LicensingException::class);
        self::getContainer()->get(DocumentStorage::class)->read($document);
    }

    public function testAnIssuedDocumentCannotBeDeleted(): void
    {
        $this->em->remove($this->documentOf($this->licence()));
        $refusal = null;

        try {
            $this->em->flush();
        } catch (Throwable $exception) {
            $refusal = $exception;
        }

        self::assertInstanceOf(ImmutableRecordException::class, $refusal);
    }

    public function testNothingIsIssuedWhenThePdfCannotBeStored(): void
    {
        $application = $this->approved();
        // A file where the company's folder should be makes the storage fail.
        $root = self::getContainer()->getParameter('env(SOLIDINVOICE_CONFIG_DIR)') . '/documents/' . $this->company->getId();
        new Filesystem()->remove($root);
        new Filesystem()->dumpFile($root, 'in the way');

        try {
            self::getContainer()->get(LicensingWorkflow::class)->issue($application, $this->clerk);
            self::fail('Expected the issue to fail');
        } catch (\Symfony\Component\Filesystem\Exception\IOException) {
        } finally {
            new Filesystem()->remove($root);
        }

        $this->em->clear();
        self::assertSame(0, $this->em->getRepository(Licence::class)->count());
        self::assertSame(0, $this->em->getRepository(IssuedDocument::class)->count());
    }

    public function testAPartReceiptAddsUpAcrossEarlierPayments(): void
    {
        $application = $this->invoiced();
        $this->receiptFor($application, 40000);
        $receipt = $this->receiptFor($application, 25000);

        self::assertSame(ReceiptType::Partial, $receipt->getType());

        $values = self::getContainer()->get(DocumentValues::class)->forReceipt($receipt, 'code');

        self::assertSame('$1,000.00', $values['invoice_total']);
        self::assertSame('$400.00', $values['previously_paid']);
        self::assertSame('$250.00', $values['allocated']);
        self::assertSame('$350.00', $values['balance']);
        self::assertSame('', $values['credit']);
        self::assertStringContainsString($application->getNumber(), $values['description']);
        self::assertNotSame('', $values['invoice_number']);
    }

    public function testAFullReceiptStillFitsOnOnePage(): void
    {
        $values = [
            'client' => 'Mulungushi International Conference Centre and Lodges Limited',
            'client_contact' => 'Chanda Mwale, chanda.mwale@example.com',
            'client_address' => 'Plot 1234 Great East Road, Lusaka, 10101, Zambia',
            'description' => "Public Performance licence fee (ZAM-APP-000001), invoice 1\nBroadcasting licence fee (ZAM-APP-000002), invoice 2\nInvoice 3",
            'invoice_total' => '$1.00',
            'previously_paid' => '$1.00',
            'allocated' => '$1.00',
            'balance' => '$1.00',
            'credit' => '$1.00',
            'payment_reference' => 'STMT-1',
            'verification_code' => 'abc',
            'verification_url' => 'https://example.com/verify/document/0123456789abcdef0123456789abcdef',
        ];
        $template = self::getContainer()->get(DocumentTemplates::class)->current(DocumentKind::PartialReceipt);
        $pdf = self::getContainer()->get(DocumentPdf::class)->generate(self::getContainer()->get(DocumentRenderer::class)->render($template, $values));

        self::assertSame(1, preg_match_all('#/Type /Page\b#', $pdf));
    }

    public function testMoneyHeldAsCreditIsReceiptedWithoutAnInvoice(): void
    {
        $receipt = self::getContainer()->get(ReceiptIssuer::class)->issue($this->verifiedPayment($this->client(), 5000), $this->clerk);
        $values = self::getContainer()->get(DocumentValues::class)->forReceipt($receipt, 'code');

        self::assertSame('$50.00', $values['amount']);
        self::assertSame('$50.00', $values['credit']);
        self::assertArrayNotHasKey('balance', $values);
    }

    public function testReissuingTheSameReceiptKeepsItsDocument(): void
    {
        $payment = $this->verifiedPayment($this->client(), 5000);
        $issuer = self::getContainer()->get(ReceiptIssuer::class);

        self::assertSame($issuer->issue($payment, $this->clerk), $issuer->issue($payment, $this->clerk));
        self::assertSame(1, $this->em->getRepository(IssuedDocument::class)->count());
    }

    public function testVerificationFollowsTheLicence(): void
    {
        $licence = $this->licence();
        $code = $licence->getVerificationCode();

        self::assertSame(VerificationStatus::Valid, $this->statusOf($code));
        self::assertSame(VerificationStatus::Valid, $this->statusOf(strtoupper(chunk_split($code, 4, '-'))));

        // Renewed early, the old licence still runs to its end date.
        $licence->markStatus(LicenceStatus::Renewed);
        self::assertSame(VerificationStatus::Valid, $this->statusOf($code));

        $this->setDate($licence, 'validFrom', '+2 days');
        self::assertSame(VerificationStatus::NotYetValid, $this->statusOf($code));

        // Past its end date but not yet marked by the daily job.
        $this->setDate($licence, 'validFrom', '-1 year');
        $this->setDate($licence, 'validUntil', '-1 day');
        self::assertSame(VerificationStatus::Expired, $this->statusOf($code));

        self::getContainer()->get(LicensingWorkflow::class)->revoke($licence, 'Fraud', $this->approver);
        self::assertSame(VerificationStatus::Revoked, $this->statusOf($code));
    }

    public function testAReversedPaymentShowsOnItsReceipt(): void
    {
        $payment = $this->verifiedPayment($this->client(), 5000);
        $receipt = self::getContainer()->get(ReceiptIssuer::class)->issue($payment, $this->clerk);
        $code = $this->em->getRepository(IssuedDocument::class)->findOneBy(['receipt' => $receipt])?->getVerificationCode() ?? '';

        self::assertSame(VerificationStatus::Valid, $this->statusOf($code));

        self::getContainer()->get(ReversalService::class)->reverse($payment, null, BigInteger::of(5000), 'Cheque bounced', $this->clerk, $this->approver, 'r1');

        self::assertSame(VerificationStatus::Reversed, $this->statusOf($code));
    }

    public function testAnyoneCanVerifyALicenceWithoutSigningIn(): void
    {
        $licence = $this->licence();
        $client = $licence->getClient();
        $code = $licence->getVerificationCode();

        self::ensureKernelShutdown();
        $browser = self::createClient();
        $browser->request(Request::METHOD_GET, '/verify/document/' . $code);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Genuine and valid');
        self::assertSelectorTextContains('body', $licence->getNumber());
        self::assertSelectorTextContains('body', (string) $client->getName());
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex, nofollow');

        $browser->request(Request::METHOD_GET, '/verify/document');
        self::assertResponseIsSuccessful();
        $browser->submitForm('Verify', ['code' => 'nonsense'], Request::METHOD_GET);
        self::assertResponseStatusCodeSame(404);
        self::assertSelectorTextContains('body', 'No document has this code');
    }

    public function testOnlyTheCompanysOwnStaffCanDownloadThePdf(): void
    {
        $document = $this->documentOf($this->licence());
        $url = '/licensing/documents/' . $document->getId();
        $staff = UserFactory::createOne(['companies' => [$this->company]]);
        $stranger = UserFactory::createOne(['companies' => [CompanyFactory::createOne()]]);

        self::ensureKernelShutdown();
        $browser = self::createClient();
        $browser->request(Request::METHOD_GET, $url);
        self::assertResponseRedirects();

        $browser->loginUser($stranger);
        $browser->request(Request::METHOD_GET, $url);
        self::assertResponseStatusCodeSame(404);

        self::ensureKernelShutdown();
        $browser = self::createClient();
        $browser->loginUser($staff);
        $browser->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
    }

    private function statusOf(string $code): ?VerificationStatus
    {
        $this->em->flush();

        return self::getContainer()->get(DocumentVerifier::class)->verify($code)?->status;
    }

    private function setDate(Licence $licence, string $property, string $date): void
    {
        new ReflectionProperty($licence, $property)->setValue($licence, new DateTimeImmutable($date));
    }

    private function documentOf(Licence $licence): IssuedDocument
    {
        $document = $this->em->getRepository(IssuedDocument::class)->findOneBy(['licence' => $licence]);
        self::assertInstanceOf(IssuedDocument::class, $document);

        return $document;
    }

    private function pathOf(IssuedDocument $document): string
    {
        return self::getContainer()->getParameter('env(SOLIDINVOICE_CONFIG_DIR)') . '/documents/' . $document->getStoragePath();
    }

    private function client(): Client
    {
        return ClientFactory::createOne(['company' => $this->company, 'currencyCode' => 'USD', 'archived' => null]);
    }

    private function verifiedPayment(Client $client, int $amount): Payment
    {
        $payment = PaymentFactory::createOne(['company' => $this->company, 'client' => $client, 'totalAmount' => $amount, 'currencyCode' => 'USD', 'status' => PaymentStatus::Captured, 'completed' => new DateTimeImmutable()]);
        self::getContainer()->get(PaymentVerifier::class)->verify($payment, VerificationMethod::BankStatement, 'STMT-' . $payment->getId(), $this->clerk);

        return $payment;
    }

    private function receiptFor(LicenceApplication $application, int $amount): Receipt
    {
        $payment = $this->verifiedPayment($application->getClient(), $amount);
        $invoice = $application->getInvoice();
        self::assertNotNull($invoice);
        self::getContainer()->get(PaymentAllocator::class)->allocate($payment, $invoice, BigInteger::of($amount), $this->clerk, 'k-' . $payment->getId());

        return self::getContainer()->get(ReceiptIssuer::class)->issue($payment, $this->clerk);
    }

    private function assessed(int $declared, int $verified, bool $paymentFirst): LicenceApplication
    {
        $type = new LicenceType('PUB', 'Public Performance', 'USD', BigInteger::of(100000), BigInteger::zero(), 12, 'venue', $paymentFirst);
        $type->setCompany($this->company);

        $this->em->persist($type);
        $this->em->flush();

        $flow = self::getContainer()->get(LicensingWorkflow::class);
        $application = $flow->apply($this->client(), $type, ['units' => $declared, 'music_started' => false], $this->clerk);
        $flow->submit($application, $this->clerk);
        $flow->assess($application, ['units' => $verified, 'music_started' => false], true, 'Inspected', $this->assessor);

        return $application;
    }

    private function invoiced(): LicenceApplication
    {
        $application = $this->assessed(1, 1, true);
        self::getContainer()->get(LicensingWorkflow::class)->invoice($application, $this->clerk);

        return $application;
    }

    private function approved(int $declared = 1, int $verified = 1): LicenceApplication
    {
        $application = $this->assessed($declared, $verified, false);
        self::getContainer()->get(LicensingWorkflow::class)->decide($application, true, 'Meets criteria', $this->approver);

        return $application;
    }

    private function licence(int $declared = 1, int $verified = 1): Licence
    {
        return self::getContainer()->get(LicensingWorkflow::class)->issue($this->approved($declared, $verified), $this->clerk);
    }
}
