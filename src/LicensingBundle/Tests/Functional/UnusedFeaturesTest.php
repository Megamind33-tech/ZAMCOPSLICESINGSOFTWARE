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

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use SolidInvoice\ClientBundle\Test\Factory\ClientFactory;
use SolidInvoice\CoreBundle\Entity\CompanyUser;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\CoreBundle\Feature\OfficeFeatures;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\SaasBundle\Feature\Feature;
use SolidInvoice\UserBundle\Test\Factory\UserFactory;
use SolidWorx\Platform\PlatformBundle\Feature\FeatureGate;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The office has no products, quotes or recurring invoices: nothing offers them and their addresses lead nowhere.
 */
#[Group('functional')]
final class UnusedFeaturesTest extends WebTestCase
{
    use EnsureApplicationInstalled;

    private KernelBrowser $browser;

    private string $clientPage;

    protected function setUp(): void
    {
        parent::setUp();

        $user = UserFactory::createOne(['totpSecret' => 'JBSWY3DPEHPK3PXP', 'companies' => [$this->company]]);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->getRepository(CompanyUser::class)->findOneBy(['user' => $user])?->setStaffRoles(StaffRole::cases());
        $em->flush();
        $this->clientPage = '/clients/view/' . ClientFactory::createOne(['company' => $this->company, 'currencyCode' => 'ZMW'])->getId();
        self::ensureKernelShutdown();

        $_SERVER['SOLIDINVOICE_SINGLE_OFFICE'] = '1';
        $this->browser = self::createClient();
        $this->browser->loginUser($user);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['SOLIDINVOICE_SINGLE_OFFICE'], $_ENV['SOLIDINVOICE_SINGLE_OFFICE']);
        parent::tearDown();
    }

    public function testNoPageOffersThem(): void
    {
        foreach (['/dashboard', $this->clientPage, '/invoices/', '/invoices/create?other=1', '/settings', '/settings/custom-fields', '/settings/custom-fields/new', '/profile/notifications'] as $page) {
            $crawler = $this->browser->request('GET', $page);
            self::assertResponseIsSuccessful($page);

            foreach (['/products', '/quotes', '/invoices/recurring'] as $path) {
                self::assertCount(0, $crawler->filter('a[href^="' . $path . '"]'), $page . ' links to ' . $path);
            }

            self::assertDoesNotMatchRegularExpression('/\b(quotes?|quotations?|products?|recurring)\b/i', $crawler->filter('body')->text(), $page);
        }
    }

    public function testTheirAddressesLeadNowhere(): void
    {
        foreach (['/products/', '/products/add', '/quotes/', '/quotes/create', '/invoices/recurring', '/invoices/recurring/create', '/api/quotes', '/api/products', '/api/recurring-invoices', '/_components/CreateQuote', '/_components/CreateRecurringInvoice'] as $path) {
            $this->browser->request('GET', $path);
            self::assertResponseStatusCodeSame(404, $path);
        }

        $gate = self::getContainer()->get(FeatureGate::class);
        self::assertFalse($gate->isEnabled(Feature::Products->value));
        self::assertTrue($gate->isEnabled(Feature::OnlinePayments->value));
    }

    public function testOtherInstallationsKeepThem(): void
    {
        $features = new OfficeFeatures(false);

        foreach (Feature::cases() as $feature) {
            self::assertTrue($features->uses($feature));
        }
    }
}
