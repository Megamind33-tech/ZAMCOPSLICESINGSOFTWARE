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
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\CoreBundle\Entity\CompanyUser;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidInvoice\LicensingBundle\Service\OfficeCreator;
use SolidInvoice\LicensingBundle\Service\TariffInstaller;
use SolidInvoice\UserBundle\Entity\User;
use SolidInvoice\UserBundle\Test\Factory\UserFactory;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantManager;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[Group('functional')]
final class SingleOfficeTest extends WebTestCase
{
    use EnsureApplicationInstalled;

    protected function tearDown(): void
    {
        unset($_SERVER['SOLIDINVOICE_SINGLE_OFFICE'], $_ENV['SOLIDINVOICE_SINGLE_OFFICE']);
        parent::tearDown();
    }

    public function testNobodyIsOfferedAnotherCompany(): void
    {
        $user = UserFactory::createOne(['totpSecret' => 'JBSWY3DPEHPK3PXP', 'companies' => [$this->company]]);
        self::ensureKernelShutdown();
        $_SERVER['SOLIDINVOICE_SINGLE_OFFICE'] = '1';
        $client = self::createClient();
        $client->loginUser($user);

        $client->request('GET', '/dashboard');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a[href="/tenant/onboarding"]');
        self::assertSelectorTextNotContains('body', 'Workspaces');
        self::assertSelectorTextContains('body', 'Work waiting');

        $client->request('GET', '/settings');
        self::assertSelectorNotExists('.settings-danger-zone');

        $client->request('GET', '/tenant/onboarding');
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheOfficeIsThereWhenTheFirstUserSignsIn(): void
    {
        $user = UserFactory::createOne(['totpSecret' => 'JBSWY3DPEHPK3PXP', 'companies' => []]);
        $left = UserFactory::createOne(['totpSecret' => 'JBSWY3DPEHPK3PXP', 'companies' => []]);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->remove($em->getReference(Company::class, $this->company->getId()));
        $em->flush();
        self::ensureKernelShutdown();
        $_SERVER['SOLIDINVOICE_SINGLE_OFFICE'] = '1';
        $client = self::createClient();
        $client->followRedirects();

        $client->loginUser($user);
        $client->request('GET', '/dashboard');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Work waiting');
        self::assertSelectorTextNotContains('body', 'set up');
        self::assertCount(1, self::getContainer()->get(EntityManagerInterface::class)->getRepository(Company::class)->findAll());

        $client->request('GET', '/settings');
        self::assertInputValueSame('settings[company][contact_details][email]', 'info@zamcops.org');

        // Signing in is not a way into the office for somebody who was never invited, or who has left.
        $client->loginUser($left);
        $client->request('GET', '/dashboard');
        self::assertResponseStatusCodeSame(403);
        self::assertSelectorTextContains('body', 'Ask the administrator to invite you');
        self::assertCount(1, self::getContainer()->get(EntityManagerInterface::class)->getRepository(Company::class)->findAll());
    }

    public function testTheInstallationCreatesTheOffice(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = UserFactory::createOne(['totpSecret' => 'JBSWY3DPEHPK3PXP', 'companies' => []]);
        $second = UserFactory::createOne(['totpSecret' => 'JBSWY3DPEHPK3PXP', 'companies' => []]);
        $em->remove($em->getReference(Company::class, $this->company->getId()));
        $em->flush();
        self::getContainer()->get(TenantManager::class)->clear();
        $em->clear();

        $creator = new OfficeCreator(self::getContainer()->get('doctrine'), self::getContainer()->get(TariffInstaller::class), true);
        $user = $em->find(User::class, $user->getId());
        self::assertInstanceOf(User::class, $user);
        $creator->createFor($user);
        // Running the installation again changes nothing
        $creator->createFor($second);

        $companies = $em->getRepository(Company::class)->findAll();
        self::assertCount(1, $companies);
        self::assertSame('ZAMCOPS', $companies[0]->getName());
        self::assertSame('ZM', $companies[0]->getCountry());
        self::assertSame(27, (int) $em->createQuery('SELECT COUNT(t) FROM ' . LicenceType::class . ' t')->getSingleScalarResult());
        $membership = $em->getRepository(CompanyUser::class)->findOneBy(['user' => $user]);
        self::assertTrue($membership?->hasStaffRole(StaffRole::Administrator));
    }
}
