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

namespace SolidInvoice\SaasBundle\Tests\Functional;

use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use SolidInvoice\ClientBundle\Test\Factory\ClientFactory;
use SolidInvoice\ClientBundle\Test\Factory\ContactFactory;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\CoreBundle\Entity\Discount;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Entity\Line;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\InvoiceBundle\Test\Factory\InvoiceFactory;
use SolidInvoice\QuoteBundle\Entity\Quote;
use SolidInvoice\QuoteBundle\Test\Factory\QuoteFactory;
use SolidWorx\Platform\PlatformBundle\Feature\FeatureGate;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;

/**
 * Verifies that the PDF base template, the legacy PDF templates, the client
 * portal and the emails never advertise
 * upstream, whether or not the plan includes `custom_branding`.
 */
#[Group('functional')]
final class PdfBaseCustomBrandingGateTest extends KernelTestCase
{
    use EnsureApplicationInstalled;

    #[TestWith([true])]
    #[TestWith([false])]
    public function testUpstreamIsNeverAdvertised(bool $customBranding): void
    {
        $this->stubCustomBranding($customBranding);

        $twig = $this->twig();
        $invoice = $this->createFixtureInvoice();

        self::assertStringNotContainsString('Powered by', $twig->render('@SolidInvoiceInvoice/Templates/classic/pdf.html.twig', ['invoice' => $invoice]));
        $quote = $this->createQuote($invoice);

        self::assertStringNotContainsString('g02-powered-by', $twig->render('@SolidInvoiceInvoice/Email/invoice.html.twig', ['invoice' => $invoice]));
        self::assertStringNotContainsString('Powered by', $twig->render('@SolidInvoiceInvoice/Pdf/invoice.html.twig', ['invoice' => $invoice]));
        self::assertStringNotContainsString('Powered by', $twig->render('@SolidInvoiceQuote/Pdf/quote.html.twig', ['quote' => $quote]));
        self::assertStringNotContainsString('ext-doc-footer', $twig->render('@SolidInvoiceInvoice/external_invoice_view.html.twig', ['invoice' => $invoice]));
    }

    private function reloadCompany(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $company = $em->find(Company::class, $this->company->getId());
        self::assertInstanceOf(Company::class, $company);
        $this->company = $company;

        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
    }

    private function stubCustomBranding(bool $enabled): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();

        $featureGate = $this->createStub(FeatureGate::class);
        $featureGate->method('isEnabled')
            ->willReturnCallback(static fn (string $key): bool => $key === 'custom_branding' ? $enabled : true);
        self::getContainer()->set(FeatureGate::class, $featureGate);

        $this->reloadCompany();
    }

    private function twig(): Environment
    {
        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);

        return $twig;
    }

    private function createQuote(Invoice $invoice): Quote
    {
        return QuoteFactory::createOne([
            'company' => $this->company,
            'client' => $invoice->getClient(),
            'users' => $invoice->getUsers()->toArray(),
        ]);
    }

    private function createFixtureInvoice(): Invoice
    {
        $client = ClientFactory::createOne([
            'company' => $this->company,
            'name' => 'Acme Corp',
            'currencyCode' => 'USD',
        ]);

        $contact = ContactFactory::createOne([
            'client' => $client,
            'company' => $this->company,
            'firstName' => 'Jane',
            'lastName' => 'Doe',
            'email' => 'jane@example.com',
        ]);

        return InvoiceFactory::createOne([
            'company' => $this->company,
            'client' => $client,
            'status' => InvoiceStatus::Pending,
            'invoiceId' => 'INV-FIXTURE-001',
            'due' => CarbonImmutable::now()->addDays(14),
            'paidDate' => null,
            'archived' => null,
            'terms' => 'Payment due within 30 days.',
            'notes' => 'Thank you for your business.',
            'balance' => BigInteger::of(150000),
            'total' => BigInteger::of(150000),
            'baseTotal' => BigInteger::of(150000),
            'tax' => BigInteger::of(0),
            'discount' => new Discount()
                ->setType(null),
            'lines' => [
                new Line()
                    ->setDescription('Sample line item')
                    ->setPrice(BigInteger::of(75000))
                    ->setQty(2)
                    ->setTotal(BigInteger::of(150000)),
            ],
            'users' => [$contact],
        ]);
    }
}
