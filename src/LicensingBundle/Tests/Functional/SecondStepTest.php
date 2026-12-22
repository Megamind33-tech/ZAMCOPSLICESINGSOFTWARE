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
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\Group;
use SolidInvoice\CoreBundle\Entity\CompanyUser;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\FinanceBundle\Entity\AuditEvent;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\UserBundle\Entity\User;
use SolidInvoice\UserBundle\Test\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Whoever gives out roles, sets fees, approves or handles money signs in with a code from their phone as well.
 */
#[Group('functional')]
final class SecondStepTest extends WebTestCase
{
    use EnsureApplicationInstalled;

    private const string PASSWORD = 'a-Long-password-1';

    private const string SECRET = 'JBSWY3DPEHPK3PXP';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->person('admin@zamcops.example', '', StaffRole::Administrator);
        $this->person('finance@zamcops.example', '', StaffRole::Finance);
        $this->person('chief@zamcops.example', '', StaffRole::ChiefLicensingOfficer);
        $this->person('approver@zamcops.example', '', StaffRole::Approver);
        $this->person('assessor@zamcops.example', '', StaffRole::Assessor);
        $this->person('second@zamcops.example', self::SECRET, StaffRole::Administrator);
        self::ensureKernelShutdown();

        $_SERVER['SOLIDINVOICE_SINGLE_OFFICE'] = '1';
        $this->browser = self::createClient();
    }

    protected function tearDown(): void
    {
        unset($_SERVER['SOLIDINVOICE_SINGLE_OFFICE'], $_ENV['SOLIDINVOICE_SINGLE_OFFICE']);
        parent::tearDown();
    }

    public function testTheRolesThatNeedItSetItUpBeforeAnythingElse(): void
    {
        foreach (['admin', 'finance', 'chief', 'approver'] as $name) {
            $this->signIn($name);

            foreach (['/dashboard', '/invoices/', '/profile', '/licensing/staff', '/profile/two-factor'] as $page) {
                $this->browser->request('GET', $page);
                self::assertResponseRedirects('/profile/2fa', null, $name . ' ' . $page);
            }

            $this->browser->request('GET', '/profile/2fa');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('.two-factor-settings', 'Your role needs a second step');
            self::assertSelectorTextNotContains('.two-factor-settings', 'Email Authentication');
            $this->browser->getCookieJar()->clear();
        }

        $this->signIn('assessor');
        $this->browser->request('GET', '/dashboard');
        self::assertResponseIsSuccessful();
        $this->browser->request('GET', '/profile/2fa');
        self::assertSelectorTextNotContains('.two-factor-settings', 'Your role needs');
    }

    public function testThePasswordAloneIsNotEnoughOnceItIsOn(): void
    {
        $this->signIn('second');

        foreach (['/dashboard', '/licensing/staff', '/profile/2fa'] as $page) {
            $this->browser->request('GET', $page);
            self::assertResponseRedirects('http://localhost/2fa', null, $page);
        }

        $this->enter('000000');
        $this->browser->request('GET', '/dashboard');
        self::assertResponseRedirects('http://localhost/2fa');

        $this->enter(TOTP::createFromSecret(self::SECRET)->now());
        $this->browser->request('GET', '/dashboard');
        self::assertResponseIsSuccessful();

        // No other way in with the password alone
        $this->browser->request('POST', '/api/login', ['_username' => 'second@zamcops.example', '_password' => self::PASSWORD]);
        self::assertGreaterThanOrEqual(400, $this->browser->getResponse()->getStatusCode());
        self::assertStringNotContainsString('"token"', (string) $this->browser->getResponse()->getContent());
    }

    public function testGuessingCodesIsStopped(): void
    {
        $this->signIn('second');

        for ($i = 0; $i < 6; ++$i) {
            $this->enter('00000' . $i);
        }

        $this->enter(TOTP::createFromSecret(self::SECRET)->now());
        $this->browser->request('GET', '/dashboard');
        self::assertResponseRedirects('http://localhost/2fa');
    }

    public function testAnotherAdministratorHelpsSomebodyWhoLostTheirPhone(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $this->user('admin')->setTotpSecret(self::SECRET);
        $em->flush();
        $this->browser->loginUser($this->user('admin'));

        $crawler = $this->browser->request('GET', '/licensing/staff');
        // Not for themselves
        self::assertCount(1, $crawler->filter('button[name=reset_phone]'));
        self::assertSelectorTextContains('body', 'Phone code not set up yet');
        $this->browser->submit($crawler->filter('button[name=reset_phone]')->form());
        $this->browser->followRedirect();
        self::assertSelectorNotExists('button[name=reset_phone]');

        $second = $this->user('second');
        self::assertFalse($second->isTotpAuthenticationEnabled());
        self::assertSame([], $second->getBackupCodes());
        self::assertSame(1, $second->getTrustedTokenVersion());
        self::assertCount(1, self::getContainer()->get(EntityManagerInterface::class)->getRepository(AuditEvent::class)->findBy(['action' => 'staff.phone_code_reset']));
    }

    public function testTheOnlyAdministratorIsHelpedFromTheServer(): void
    {
        $application = new Application(self::$kernel ?? self::bootKernel());
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);

        self::assertSame(1, $tester->run(['command' => 'zamcops:staff:reset-phone-code', 'email' => 'nobody@zamcops.example']));
        self::assertTrue($this->user('second')->isTotpAuthenticationEnabled());

        self::assertSame(0, $tester->run(['command' => 'zamcops:staff:reset-phone-code', 'email' => 'Second@zamcops.example']));
        self::assertFalse($this->user('second')->isTotpAuthenticationEnabled());
    }

    private function person(string $email, string $secret, StaffRole $role): void
    {
        $container = self::getContainer();
        $user = UserFactory::createOne(['companies' => [$this->company], 'email' => $email, 'totpSecret' => $secret, 'backUpCodes' => '' === $secret ? [] : ['ABCDEF-123456']]);
        $user->setPassword($container->get(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD));
        $em = $container->get(EntityManagerInterface::class);
        $em->getRepository(CompanyUser::class)->findOneBy(['user' => $user])?->setStaffRoles([$role]);
        $em->flush();
    }

    private function user(string $name): User
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $user = $em->getRepository(User::class)->findOneBy(['email' => $name . '@zamcops.example']);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function signIn(string $name): void
    {
        $crawler = $this->browser->request('GET', '/login');
        $this->browser->submit($crawler->filter('form')->form(['_username' => $name . '@zamcops.example', '_password' => self::PASSWORD]));
    }

    private function enter(string $code): void
    {
        $crawler = $this->browser->request('GET', '/2fa');
        $this->browser->submit($crawler->filter('form[action="/2fa_check"]')->form(['_auth_code' => $code]));
    }
}
