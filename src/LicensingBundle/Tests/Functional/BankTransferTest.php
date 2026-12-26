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
use SolidInvoice\CoreBundle\Entity\Discount;
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\InvoiceBundle\Email\InvoiceEmail;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Entity\Line;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\InvoiceBundle\Test\Factory\InvoiceFactory;
use SolidInvoice\LicensingBundle\Enum\DocumentKind;
use SolidInvoice\LicensingBundle\Service\DocumentTemplates;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Entity\PaymentMethod;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentMethodFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Twig\Environment;
use function array_merge;

#[Group('functional')]
final class BankTransferTest extends WebTestCase
{
    use EnsureApplicationInstalled;

    private const string ACCOUNT = '9130000041991';

    private KernelBrowser $browser;

    private EntityManagerInterface $em;

    private Invoice $invoice;

    private PaymentMethod $transfer;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $_SERVER['SOLIDINVOICE_SINGLE_OFFICE'] = '1';
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $client = ClientFactory::createOne(['company' => $this->company, 'currencyCode' => 'ZMW', 'name' => 'Mosi Lodge', 'archived' => null]);
        $this->invoice = InvoiceFactory::new(['company' => $this->company, 'client' => $client, 'invoiceId' => 'INV-77', 'status' => InvoiceStatus::Pending, 'archived' => null, 'paidDate' => null, 'discount' => new Discount(), 'due' => new DateTimeImmutable('+30 days')])
            ->afterInstantiate(static function (Invoice $invoice): void {
                $invoice->addLine(new Line()->setDescription('Licence fee')->setQty(1)->setPrice(150050));
            })
            ->create();
        $this->invoice->setBalance($this->invoice->getTotal());
        $this->em->flush();
        // Every office has it from the start.
        $transfer = $this->em->getRepository(PaymentMethod::class)->findOneBy(['gatewayName' => 'bank_transfer']);
        self::assertInstanceOf(PaymentMethod::class, $transfer);
        $this->transfer = $transfer;
    }

    protected function tearDown(): void
    {
        unset($_SERVER['SOLIDINVOICE_SINGLE_OFFICE']);
        parent::tearDown();
    }

    public function testTheClientChoosesBetweenMobileMoneyAndABankTransfer(): void
    {
        $this->mobileMoney();
        $this->browser->request('GET', '/payments/create/' . $this->invoice->getUuid());
        self::assertResponseRedirects('/pay/' . $this->invoice->getUuid());
        $crawler = $this->browser->followRedirect();
        self::assertSelectorExists('form [name="mobile_money[phone]"]');
        self::assertSelectorTextNotContains('main', self::ACCOUNT);

        $this->browser->click($crawler->selectLink('Bank transfer')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Stanbic Bank, Industrial');
        self::assertSelectorTextContains('main', self::ACCOUNT);
        self::assertSelectorTextContains('main', 'INV-77');
        self::assertSelectorTextContains('main', '1,500.50');
        self::assertSelectorNotExists('main form');

        // Looking at the account is not a payment.
        self::assertSame(0, $this->em->getRepository(Payment::class)->count([]));
    }

    public function testWithoutMobileMoneyTheLinkShowsTheAccount(): void
    {
        $this->browser->request('GET', '/payments/create/' . $this->invoice->getUuid());
        $this->browser->followRedirect();
        self::assertSelectorTextContains('main', self::ACCOUNT);
        self::assertSelectorNotExists('main nav');
    }

    public function testSwitchedOffClientsAreNotToldOfIt(): void
    {
        $this->mobileMoney();
        $this->transfer->setEnabled(false);
        $this->em->flush();

        $this->browser->request('GET', '/pay/' . $this->invoice->getUuid() . '?by=bank');
        self::assertSelectorExists('form [name="mobile_money[phone]"]');
        self::assertSelectorNotExists('main nav');
        self::assertStringNotContainsString(self::ACCOUNT, $this->pdf());
    }

    public function testTheAccountIsOnTheInvoiceUntilItIsPaid(): void
    {
        foreach ([$this->pdf(), $this->email(), $this->page()] as $paper) {
            self::assertStringContainsString(self::ACCOUNT, $paper);
            self::assertStringContainsString('SBICZMLX', $paper);
            self::assertStringContainsString('INV-77', $paper);
        }

        $this->invoice->setStatus(InvoiceStatus::Paid)->setBalance(BigInteger::zero());
        $this->em->flush();

        foreach ([$this->pdf(), $this->email(), $this->page()] as $paper) {
            self::assertStringNotContainsString(self::ACCOUNT, $paper);
        }
    }

    public function testTheInvoiceOffersBothWaysToPay(): void
    {
        $this->mobileMoney();
        $link = '/payments/create/' . $this->invoice->getUuid();

        foreach ([$this->pdf(), $this->email()] as $paper) {
            self::assertStringContainsString('How to pay', $paper);
            self::assertStringContainsString('Option 1: Mobile money, online', $paper);
            self::assertStringContainsString($link, $paper);
            // Something to click, not a long web address to read.
            self::assertStringContainsString('Pay by mobile money', $paper);
            self::assertStringNotContainsString($link . '</a>', $paper);
            self::assertStringContainsString('Option 2: Bank transfer', $paper);
            self::assertStringContainsString(self::ACCOUNT, $paper);
        }
    }

    public function testEveryDesignOfTheInvoiceHasTheAccount(): void
    {
        foreach (['classic', 'compact', 'editorial', 'friendly', 'modern', 'monochrome', 'photographer', 'studio'] as $design) {
            self::assertStringContainsString(self::ACCOUNT, self::getContainer()->get(Environment::class)->render('@SolidInvoiceInvoice/Templates/' . $design . '/pdf.html.twig', ['invoice' => $this->invoice]), $design);
        }
    }

    public function testItIsTheAccountOnTheReceipt(): void
    {
        $templates = self::getContainer()->get(DocumentTemplates::class);
        $settings = DocumentTemplates::settingsOf($templates->current(DocumentKind::Receipt));
        $templates->publish(DocumentKind::Receipt, array_merge($settings, ['bank_account_number' => '55501']), new Actor('u', 'Clerk'));
        self::assertStringContainsString('55501', $this->pdf());

        $templates->publish(DocumentKind::Receipt, array_merge($settings, ['bank_account_number' => '']), new Actor('u', 'Clerk'));
        self::assertStringNotContainsString('SBICZMLX', $this->pdf());
    }

    private function mobileMoney(): void
    {
        PaymentMethodFactory::createOne(['company' => $this->company, 'name' => 'Mobile money', 'gatewayName' => 'mobile-money', 'factoryName' => 'lenco', 'internal' => false, 'enabled' => true, 'config' => ['api_token' => 'x', 'sandbox' => false]]);
    }

    private function pdf(): string
    {
        return self::getContainer()->get(Environment::class)->render('@SolidInvoiceInvoice/Pdf/invoice.html.twig', ['invoice' => $this->invoice]);
    }

    private function email(): string
    {
        $email = new InvoiceEmail($this->invoice);

        return self::getContainer()->get(Environment::class)->render((string) $email->getHtmlTemplate(), $email->getContext() + ['invoice' => $this->invoice]);
    }

    private function page(): string
    {
        $this->browser->request('GET', '/view/invoice/' . $this->invoice->getUuid());
        self::assertResponseIsSuccessful();

        return (string) $this->browser->getResponse()->getContent();
    }
}
