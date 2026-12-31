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
use SolidInvoice\ClientBundle\Test\Factory\ClientFactory;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\CompanyUser;
use SolidInvoice\CoreBundle\Entity\Discount;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\FinanceBundle\Entity\PaymentProof;
use SolidInvoice\FinanceBundle\Entity\PaymentVerification;
use SolidInvoice\FinanceBundle\Entity\Receipt;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Entity\Line;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\InvoiceBundle\Test\Factory\InvoiceFactory;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Exception\InvalidPaymentException;
use SolidInvoice\PaymentBundle\Manager\ManualPaymentManager;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentMethodFactory;
use SolidInvoice\UserBundle\Entity\User;
use SolidInvoice\UserBundle\Test\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use function file_put_contents;
use function sys_get_temp_dir;
use function tempnam;

/**
 * In this office a payment recorded by hand on an invoice comes with its proof.
 */
#[Group('functional')]
final class PaymentProofTest extends WebTestCase
{
    use EnsureApplicationInstalled;

    private KernelBrowser $browser;

    private EntityManagerInterface $em;

    private User $finance;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $_SERVER['SOLIDINVOICE_SINGLE_OFFICE'] = '1';
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->finance = UserFactory::createOne(['companies' => [$this->company], 'totpSecret' => 'JBSWY3DPEHPK3PXP', 'enabled' => true, 'verified' => true]);
        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
        $membership = $this->em->getRepository(CompanyUser::class)->findOneBy(['user' => $this->finance->getId()]);
        self::assertInstanceOf(CompanyUser::class, $membership);
        $membership->setStaffRoles([StaffRole::Finance]);
        $this->em->flush();
        $this->browser->loginUser($this->finance);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['SOLIDINVOICE_SINGLE_OFFICE'], $_ENV['SOLIDINVOICE_SINGLE_OFFICE']);
        parent::tearDown();
    }

    public function testAPaymentOnAnInvoiceNeedsItsProof(): void
    {
        $bank = PaymentMethodFactory::createOne(['company' => $this->company, 'name' => 'Bank transfer', 'gatewayName' => 'office_bank', 'factoryName' => 'offline', 'internal' => true, 'enabled' => true]);
        $invoice = $this->invoice();
        $page = '/payments/create/' . $invoice->getUuid();
        $crawler = $this->browser->request(Request::METHOD_GET, $page);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[type="file"][name="payment[proof]"]');

        $token = $crawler->filter('input[name="payment[_token]"]');
        $values = ['payment' => [
            'payment_method' => (string) $bank->getId(),
            'amount' => '250.00',
            'reference' => 'TT-5',
            '_token' => $token->count() > 0 ? $token->attr('value') : 'csrf-token',
        ]];
        $origin = ['HTTP_ORIGIN' => 'http://localhost'];

        $this->browser->request(Request::METHOD_POST, $page, $values, [], $origin);
        self::assertSelectorTextContains('body', 'Attach the proof of payment');
        self::assertSame(0, $this->em->getRepository(Payment::class)->count([]));

        $path = (string) tempnam(sys_get_temp_dir(), 'slip');
        file_put_contents($path, "%PDF-1.4\ntransfer advice");
        $values['payment']['proof_matches'] = '1';
        $this->browser->request(Request::METHOD_POST, $page, $values, ['payment' => ['proof' => new UploadedFile($path, 'advice.pdf', 'application/pdf', null, true)]], $origin);
        self::assertResponseRedirects();
        self::assertSame(1, $this->em->getRepository(Payment::class)->count([]));
        self::assertSame(1, $this->em->getRepository(PaymentProof::class)->count([]));
        // Saving it with its proof confirms it, and its receipt is made at once.
        self::assertSame(1, $this->em->getRepository(PaymentVerification::class)->count([]));
        self::assertSame(1, $this->em->getRepository(Receipt::class)->count([]));
    }

    public function testTheApiAndAssistantCannotRecordMoneyWithoutAProof(): void
    {
        PaymentMethodFactory::createOne(['company' => $this->company, 'name' => 'Cash', 'gatewayName' => 'cash', 'factoryName' => 'offline', 'internal' => true, 'enabled' => true]);
        $invoice = $this->invoice();

        $this->expectException(InvalidPaymentException::class);
        self::getContainer()->get(ManualPaymentManager::class)->record($invoice, BigInteger::of(25000));
    }

    private function invoice(): Invoice
    {
        $client = ClientFactory::createOne(['company' => $this->company, 'currencyCode' => 'USD', 'name' => 'Mosi Lodge', 'archived' => null]);
        $invoice = InvoiceFactory::new(['company' => $this->company, 'status' => InvoiceStatus::Pending, 'client' => $client, 'paidDate' => null, 'due' => new DateTimeImmutable('+30 days'), 'discount' => new Discount(), 'archived' => null])
            ->afterInstantiate(static function (Invoice $invoice): void {
                $invoice->addLine(new Line()->setDescription('Licence fee')->setQty(1)->setPrice(25000));
            })
            ->create();
        $invoice->setBalance($invoice->getTotal());
        $this->em->flush();

        return $invoice;
    }
}
