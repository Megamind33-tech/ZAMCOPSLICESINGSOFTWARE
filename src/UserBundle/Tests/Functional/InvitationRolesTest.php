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
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\CoreBundle\Entity\CompanyUser;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\UserBundle\Entity\User;
use SolidInvoice\UserBundle\Entity\UserInvitation;
use SolidInvoice\UserBundle\Test\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\HttpFoundation\Request;
use function array_search;

#[Group('functional')]
final class InvitationRolesTest extends WebTestCase
{
    use EnsureApplicationInstalled;

    private KernelBrowser $browser;

    private EntityManagerInterface $em;

    private User $admin;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->admin = UserFactory::createOne(['companies' => [$this->company]]);
        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->membership($this->admin)->setStaffRoles([StaffRole::Administrator]);
        $this->em->flush();
        $this->browser->loginUser($this->admin);
    }

    public function testRolesChosenOnTheInvitationAreGivenOnJoining(): void
    {
        $existing = UserFactory::createOne(['email' => 'officer@example.com', 'companies' => []]);
        $this->browser->request(Request::METHOD_GET, '/users/invite');
        self::assertSelectorExists('input[name="user_invite[staffRoles][]"]');

        // Somebody who already has an account is added as a member when they accept
        $invitation = new UserInvitation();
        $invitation->setEmail('officer@example.com')
            ->setInvitedBy($this->admin)
            ->setStaffRoles([StaffRole::Assessor, StaffRole::Finance]);
        $invitation->setCompany($this->em->find(Company::class, $this->company->getId()));
        $this->em->persist($invitation);
        $this->em->flush();

        // The person invited is not signed in
        $this->browser->restart();
        $this->browser->enableReboot();
        $this->browser->request(Request::METHOD_GET, '/invite/accept/' . $invitation->getId()?->toBase32());
        self::assertResponseRedirects('/login');
        $this->em = self::getContainer()->get(EntityManagerInterface::class);

        self::assertSame([StaffRole::Assessor, StaffRole::Finance], $this->membership($existing)->getStaffRoles());
    }

    public function testRolesChosenInTheFormAreKept(): void
    {
        $this->browser->request(Request::METHOD_GET, '/users/invite');
        $form = $this->browser->getCrawler()->selectButton('Send Invitation')->form(['user_invite[email]' => 'new@example.com']);
        $issuer = $form->get('user_invite[staffRoles]')[array_search(StaffRole::Issuer, StaffRole::cases(), true)];
        self::assertInstanceOf(ChoiceFormField::class, $issuer);
        $issuer->tick();
        $this->browser->submit($form);

        $invitation = $this->em->getRepository(UserInvitation::class)->findOneBy(['email' => 'new@example.com']);
        self::assertSame([StaffRole::Issuer], $invitation?->getStaffRoles());

        $this->browser->request(Request::METHOD_GET, '/users');
        self::assertSelectorExists('a[href="/licensing/staff"]');
    }

    public function testOnlyAnAdministratorChoosesRoles(): void
    {
        $this->membership($this->admin)->setStaffRoles([StaffRole::Finance]);
        $this->em->flush();

        $this->browser->request(Request::METHOD_GET, '/users/invite');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('input[name="user_invite[staffRoles][]"]');
    }

    private function membership(User $user): CompanyUser
    {
        $membership = $this->em->getRepository(CompanyUser::class)->findOneBy(['user' => $user->getId()]);
        self::assertInstanceOf(CompanyUser::class, $membership);
        $this->em->refresh($membership);

        return $membership;
    }
}
