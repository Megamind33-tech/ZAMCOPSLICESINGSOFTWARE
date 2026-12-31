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

namespace SolidInvoice\UserBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\CompanyUser;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\UserBundle\Test\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use function array_values;

#[Group('functional')]
final class AdminAccessTest extends WebTestCase
{
    use EnsureApplicationInstalled;

    private const array PAGES = ['/users', '/users/invite', '/tax/rates', '/tax/rates/add', '/settings', '/settings/custom-fields', '/notifications/integrations', '/payments/methods', '/licensing/staff', '/profile/api'];

    public function testOnlyAnAdministratorOpensTheSetUpPages(): void
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();
        $browser->disableReboot();
        $user = UserFactory::createOne(['companies' => [$this->company]]);
        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $browser->loginUser($user);

        $give = static function (StaffRole ...$roles) use ($em, $user): void {
            $membership = $em->getRepository(CompanyUser::class)->findOneBy(['user' => $user->getId()]);
            self::assertInstanceOf(CompanyUser::class, $membership);
            $membership->setStaffRoles(array_values($roles));
            $em->flush();
        };

        $give(StaffRole::Finance, StaffRole::Assessor, StaffRole::Approver, StaffRole::Issuer, StaffRole::GeneralManager, StaffRole::ChiefLicensingOfficer);

        foreach (self::PAGES as $page) {
            $browser->request(Request::METHOD_GET, $page);
            self::assertResponseStatusCodeSame(403, $page);
        }

        $give(StaffRole::Administrator);

        foreach (self::PAGES as $page) {
            $browser->request(Request::METHOD_GET, $page);
            self::assertResponseIsSuccessful($page);
        }
    }
}
