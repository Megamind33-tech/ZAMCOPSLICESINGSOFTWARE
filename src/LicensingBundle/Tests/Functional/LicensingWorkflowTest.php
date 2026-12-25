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
use SolidInvoice\FinanceBundle\Entity\ImmutableRecord;
use SolidInvoice\FinanceBundle\Entity\PaymentAllocation;
use SolidInvoice\FinanceBundle\Enum\VerificationMethod;
use SolidInvoice\FinanceBundle\Exception\FinanceException;
use SolidInvoice\FinanceBundle\Exception\ImmutableRecordException;
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\FinanceBundle\Service\AuditTrail;
use SolidInvoice\FinanceBundle\Service\PaymentAllocator;
use SolidInvoice\FinanceBundle\Service\PaymentVerifier;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\LicensingBundle\Entity\Assessment;
use SolidInvoice\LicensingBundle\Entity\Licence;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidInvoice\LicensingBundle\Enum\ApplicationStatus;
use SolidInvoice\LicensingBundle\Enum\DocumentKind;
use SolidInvoice\LicensingBundle\Enum\LicenceStatus;
use SolidInvoice\LicensingBundle\Exception\LicensingException;
use SolidInvoice\LicensingBundle\Service\DocumentPdf;
use SolidInvoice\LicensingBundle\Service\DocumentRenderer;
use SolidInvoice\LicensingBundle\Service\DocumentTemplates;
use SolidInvoice\LicensingBundle\Service\LicensingWorkflow;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use function sprintf;

#[Group('functional')]
final class LicensingWorkflowTest extends KernelTestCase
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

    public function testFeeIsBasePlusUnitsAndInvoiced(): void
    {
        $application = $this->assessed($this->type(base: 50000, unit: 10000), units: 3, verified: 2);
        $assessment = $this->em->getRepository(Assessment::class)->findOneBy(['application' => $application]);

        self::assertSame('70000', (string) $assessment->getTotalFee());

        $this->flow()->invoice($application, $this->clerk);
        $invoice = $application->getInvoice();

        self::assertNotNull($invoice);
        self::assertSame('70000', (string) $invoice->getTotal());
    }

    public function testTariffChangesDoNotAlterAnAssessedFee(): void
    {
        $type = $this->type(base: 50000, unit: 0);
        $application = $this->assessed($type, 1, 1);
        $type->reprice(BigInteger::of(99999), BigInteger::zero());
        $this->em->flush();

        $assessment = $this->em->getRepository(Assessment::class)->findOneBy(['application' => $application]);
        self::assertSame('50000', (string) $assessment->getTotalFee());
    }

    public function testApprovalNeedsADifferentPersonFromTheAssessor(): void
    {
        $application = $this->assessed($this->type(), 1, 1);

        $this->expectException(FinanceException::class);
        $this->flow()->decide($application, true, 'ok', $this->assessor);
    }

    public function testAnAssessorCannotBeOverriddenIntoApprovingARejectedRecommendation(): void
    {
        $application = $this->assessed($this->type(), 1, 1, recommended: false);

        try {
            $this->flow()->decide($application, true, 'ok', $this->approver);
            self::fail('approved an application that was not recommended');
        } catch (LicensingException $e) {
            self::assertStringContainsString('not recommend', $e->getMessage());
        }

        $this->flow()->decide($application, false, 'Premises unsuitable', $this->approver);
        self::assertSame(ApplicationStatus::Rejected, $application->getStatus());
    }

    public function testPaymentDoesNotImplyApprovalAndApprovalDoesNotImplyPayment(): void
    {
        $application = $this->assessed($this->type(), 1, 1);
        $this->flow()->invoice($application, $this->clerk);
        $this->pay($application);

        self::assertSame(ApplicationStatus::Assessed, $application->getStatus());

        try {
            $this->flow()->issue($application, $this->clerk);
            self::fail('issued a licence to an unapproved application');
        } catch (LicensingException $e) {
            self::assertStringContainsString('only an approved', $e->getMessage());
        }

        $unpaid = $this->assessed($this->type('B'), 1, 1);
        $this->flow()->invoice($unpaid, $this->clerk);
        $this->flow()->decide($unpaid, true, 'Meets criteria', $this->approver);

        $this->expectException(LicensingException::class);
        $this->expectExceptionMessage('not fully paid');
        $this->flow()->issue($unpaid, $this->clerk);
    }

    public function testIssuanceAfterApprovalAndPaymentGivesANumberedLicenceWithVerificationCode(): void
    {
        $application = $this->paidAndApproved($this->type());
        $licence = $this->flow()->issue($application, $this->clerk);
        $second = $this->flow()->issue($this->paidAndApproved($this->type('B')), $this->clerk);

        self::assertSame('ZAM-LIC-000001', $licence->getNumber());
        self::assertSame('ZAM-LIC-000002', $second->getNumber());
        self::assertSame(32, \strlen($licence->getVerificationCode()));
        self::assertSame(ApplicationStatus::Issued, $application->getStatus());
        self::assertSame(12, (int) $licence->getValidFrom()->diff($licence->getValidUntil()->modify('+1 day'))->format('%m') + 12 * (int) $licence->getValidFrom()->diff($licence->getValidUntil()->modify('+1 day'))->format('%y'));
    }

    public function testThePeriodRunsFromTheDayOfPaymentAndIsWrittenOnTheInvoice(): void
    {
        $application = $this->assessed($this->type(), 1, 1);
        $this->flow()->invoice($application, $this->clerk);
        $invoice = $application->getInvoice();

        self::assertStringContainsString('Licence period: 12 months from the date of payment', (string) $invoice->getTerms());

        $this->pay($application);
        $paidOn = new DateTimeImmutable('-10 days midnight');

        foreach ($this->em->getRepository(PaymentAllocation::class)->findBy(['invoice' => $invoice]) as $allocation) {
            $allocation->getPayment()->setCompleted($paidOn);
        }

        $this->em->flush();
        $this->flow()->decide($application, true, 'Meets criteria', $this->approver);
        $licence = $this->flow()->issue($application, $this->clerk);

        self::assertSame($paidOn->format('Y-m-d'), $licence->getValidFrom()->format('Y-m-d'));
        self::assertStringContainsString(sprintf('Licence period: %s to %s', $licence->getValidFrom()->format('d/m/Y'), $licence->getValidUntil()->format('d/m/Y')), (string) $invoice->getTerms());
    }

    public function testAPartPaymentNeverReleasesALicence(): void
    {
        $application = $this->assessed($this->type(base: 100000), 1, 1);
        $this->flow()->invoice($application, $this->clerk);
        $this->flow()->decide($application, true, 'Meets criteria', $this->approver);
        $invoice = $application->getInvoice();

        $this->pay($application, 99999);

        self::assertSame('1', (string) $invoice->getBalance());
        self::assertNotSame(InvoiceStatus::Paid, $invoice->getStatus());

        try {
            $this->flow()->issue($application, $this->clerk);
            self::fail('licence released on a part payment');
        } catch (LicensingException $e) {
            self::assertStringContainsString('in full', $e->getMessage());
        }

        $this->pay($application, 1);

        self::assertSame(LicenceStatus::Active, $this->flow()->issue($application, $this->clerk)->getStatus());
    }

    public function testAPaymentFreeTypeCanIssueWithoutAnInvoice(): void
    {
        $application = $this->assessed($this->type(paymentFirst: false), 1, 1);
        $this->flow()->decide($application, true, 'Exempt body', $this->approver);

        self::assertSame(LicenceStatus::Active, $this->flow()->issue($application, $this->clerk)->getStatus());
    }

    public function testRenewalContinuesFromOldEndDateAndMarksOldLicenceRenewed(): void
    {
        $type = $this->type();
        $old = $this->flow()->issue($this->paidAndApproved($type), $this->clerk);

        $renewal = $this->flow()->apply($old->getClient(), $type, ['units' => 1, 'music_started' => false], $this->clerk, $old);
        $this->flow()->submit($renewal, $this->clerk);
        $this->flow()->assess($renewal, ['units' => 1, 'music_started' => false], true, 'Unchanged', $this->assessor);
        $this->flow()->invoice($renewal, $this->clerk);
        $this->pay($renewal);
        $this->flow()->decide($renewal, true, 'Renew', $this->approver);
        $new = $this->flow()->issue($renewal, $this->clerk);

        self::assertSame($old->getValidUntil()->modify('+1 day')->format('Y-m-d'), $new->getValidFrom()->format('Y-m-d'));
        self::assertSame(LicenceStatus::Renewed, $old->getStatus());
    }

    public function testALicenceCanOnlyBeRenewedOnce(): void
    {
        $type = $this->type(paymentFirst: false);
        $application = $this->assessed($type, 1, 1);
        $this->flow()->decide($application, true, 'Meets criteria', $this->approver);
        $old = $this->flow()->issue($application, $this->clerk);

        // Both renewals are opened while the licence is still active.
        $first = $this->approvedRenewal($old);
        $second = $this->approvedRenewal($old);

        $this->flow()->issue($first, $this->clerk);

        try {
            $this->flow()->issue($second, $this->clerk);
            self::fail('Expected a LicensingException');
        } catch (LicensingException) {
        }

        self::assertSame(ApplicationStatus::Approved, $second->getStatus());
        self::assertSame(LicenceStatus::Renewed, $old->getStatus());
    }

    public function testRenewalMustMatchClientAndType(): void
    {
        $old = $this->flow()->issue($this->paidAndApproved($this->type()), $this->clerk);

        $this->expectException(LicensingException::class);
        $this->flow()->apply($this->client(), $old->getLicenceType(), ['units' => 1, 'music_started' => false], $this->clerk, $old);
    }

    public function testExpiryIsIdempotentAndRevokedLicencesStayRevoked(): void
    {
        $licence = $this->flow()->issue($this->paidAndApproved($this->type()), $this->clerk);
        $rc = new \ReflectionProperty($licence, 'validUntil');
        $rc->setValue($licence, new DateTimeImmutable('-1 day'));
        $this->em->flush();

        self::assertSame(1, $this->flow()->expireDue($this->clerk));
        self::assertSame(0, $this->flow()->expireDue($this->clerk));
        self::assertSame(LicenceStatus::Expired, $licence->getStatus());

        $other = $this->flow()->issue($this->paidAndApproved($this->type('B')), $this->clerk);
        $this->flow()->revoke($other, 'Fraud', $this->approver);
        $this->expectException(LicensingException::class);
        $other->markStatus(LicenceStatus::Active);
    }

    public function testAssessmentsAreImmutable(): void
    {
        $application = $this->assessed($this->type(), 1, 1);
        $assessment = $this->em->getRepository(Assessment::class)->findOneBy(['application' => $application]);
        self::assertInstanceOf(ImmutableRecord::class, $assessment);

        $this->em->createQuery('UPDATE ' . Assessment::class . ' a SET a.notes = :n')->setParameter('n', 'x');
        $rp = new \ReflectionProperty($assessment, 'notes');
        $rp->setValue($assessment, 'tampered');

        $this->expectException(ImmutableRecordException::class);
        $this->em->flush();
    }

    public function testEveryStepIsAudited(): void
    {
        $this->flow()->issue($this->paidAndApproved($this->type()), $this->clerk);

        self::assertTrue(self::getContainer()->get(AuditTrail::class)->verifyChain());
    }

    public function testTemplatesAreVersionedEscapedAndValidated(): void
    {
        $templates = self::getContainer()->get(DocumentTemplates::class);

        $v1 = $templates->publish(DocumentKind::Licence, ['organisation_name' => 'ZAMCOPS', 'accent_colour' => '#00aa00'], $this->clerk);
        $v2 = $templates->publish(DocumentKind::Licence, ['body' => 'Licensed: {{client}}', 'organisation_name' => '<b>Z</b>'], $this->clerk);

        self::assertSame(1, $v1->getVersion());
        self::assertSame(2, $v2->getVersion());
        self::assertFalse($v1->isActive());
        self::assertSame($v2, $templates->current(DocumentKind::Licence));

        $html = self::getContainer()->get(DocumentRenderer::class)->render($v2, ['client' => '<script>x</script>', 'verification_code' => 'abc']);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<b>Z</b>', $html);
        self::assertStringContainsString('Licensed: &lt;script&gt;', $html);

        $this->expectException(LicensingException::class);
        $templates->publish(DocumentKind::Receipt, ['accent_colour' => 'red'], $this->clerk);
    }

    public function testDocumentsRenderWithZamcopsDetailsAndProduceAValidPdf(): void
    {
        $templates = self::getContainer()->get(DocumentTemplates::class);
        $renderer = self::getContainer()->get(DocumentRenderer::class);
        $pdf = self::getContainer()->get(DocumentPdf::class);
        $values = ['client' => 'Acme <Ltd>', 'number' => 'ZAM-LIC-000001', 'status' => 'Active', 'verification_url' => 'https://example.org/v/abc', 'amount' => 'ZMW 10.00', 'invoice_total' => 'ZMW 10.00', 'allocated' => 'ZMW 4.00', 'balance' => 'ZMW 6.00'];

        foreach ([DocumentKind::Receipt, DocumentKind::PartialReceipt, DocumentKind::Licence] as $kind) {
            $html = $renderer->render($templates->current($kind), $values);

            self::assertStringContainsString('ZAMCOPS', $html);
            self::assertStringContainsString('Acme &lt;Ltd&gt;', $html);
            self::assertStringNotContainsString('Acme <Ltd>', $html);
            self::assertStringStartsWith('%PDF', $pdf->generate($html));
        }

        $partial = $renderer->render($templates->current(DocumentKind::PartialReceipt), $values);
        self::assertStringContainsString('not a licence', $partial);
        self::assertStringContainsString('Balance Due', $partial);
    }

    public function testTemplateRejectsUnknownKeysAndUnsafeLogos(): void
    {
        $templates = self::getContainer()->get(DocumentTemplates::class);

        try {
            $templates->publish(DocumentKind::Receipt, ['script' => 'x'], $this->clerk);
            self::fail('accepted unknown key');
        } catch (LicensingException) {
        }

        $this->expectException(LicensingException::class);
        $templates->publish(DocumentKind::Receipt, ['logo_url' => 'javascript:alert(1)'], $this->clerk);
    }

    private function pay(LicenceApplication $application, ?int $amount = null): void
    {
        $invoice = $application->getInvoice();
        $amount ??= (int) (string) $invoice->getBalance();
        $payment = PaymentFactory::createOne(['company' => $this->company, 'client' => $application->getClient(), 'totalAmount' => $amount, 'currencyCode' => 'USD', 'status' => PaymentStatus::Captured, 'completed' => new DateTimeImmutable()]);
        self::getContainer()->get(PaymentVerifier::class)->verify($payment, VerificationMethod::BankStatement, 'STMT-' . $payment->getId(), $this->clerk);
        self::getContainer()->get(PaymentAllocator::class)->allocate($payment, $invoice, BigInteger::of($amount), $this->clerk, 'k-' . $payment->getId());
    }

    private function flow(): LicensingWorkflow
    {
        return self::getContainer()->get(LicensingWorkflow::class);
    }

    private function client(): Client
    {
        return ClientFactory::createOne(['company' => $this->company, 'currencyCode' => 'USD']);
    }

    private function type(string $code = 'A', int $base = 100000, int $unit = 0, bool $paymentFirst = true): LicenceType
    {
        $type = new LicenceType($code, 'Licence ' . $code, 'USD', BigInteger::of($base), BigInteger::of($unit), 12, 'vehicle', $paymentFirst);
        $type->setCompany($this->company);
        $this->em->persist($type);
        $this->em->flush();

        return $type;
    }

    private function assessed(LicenceType $type, int $units, int $verified, bool $recommended = true): LicenceApplication
    {
        $application = $this->flow()->apply($this->client(), $type, ['units' => $units, 'music_started' => false], $this->clerk);
        $this->flow()->submit($application, $this->clerk);
        $this->flow()->assess($application, ['units' => $verified, 'music_started' => false], $recommended, 'Inspected', $this->assessor);

        return $application;
    }

    private function approvedRenewal(Licence $licence): LicenceApplication
    {
        $renewal = $this->flow()->apply($licence->getClient(), $licence->getLicenceType(), ['units' => 1, 'music_started' => false], $this->clerk, $licence);
        $this->flow()->submit($renewal, $this->clerk);
        $this->flow()->assess($renewal, ['units' => 1, 'music_started' => false], true, 'Unchanged', $this->assessor);
        $this->flow()->decide($renewal, true, 'Renew', $this->approver);

        return $renewal;
    }

    private function paidAndApproved(LicenceType $type): LicenceApplication
    {
        $application = $this->assessed($type, 1, 1);
        $this->flow()->invoice($application, $this->clerk);
        $this->pay($application);
        $this->flow()->decide($application, true, 'Meets criteria', $this->approver);

        return $application;
    }
}
