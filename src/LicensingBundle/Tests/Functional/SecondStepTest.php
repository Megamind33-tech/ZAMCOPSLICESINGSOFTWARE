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
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use function str_contains;

/**
 * The code from a phone is a choice, and an administrator helps whoever cannot sign in.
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

    public function testNobodyHasToSetItUp(): void
    {
        foreach (['admin', 'finance', 'chief', 'approver', 'assessor'] as $name) {
            $this->signIn($name);
            $this->browser->request('GET', '/dashboard');
            self::assertResponseIsSuccessful($name);
            $this->browser->request('GET', '/profile/2fa');
            self::assertResponseIsSuccessful($name);
            self::assertSelectorTextNotContains('.two-factor-settings', 'Email Authentication');
            $this->browser->getCookieJar()->clear();
        }
    }

    public function testAnAdministratorGivesSomebodyANewPassword(): void
    {
        $this->browser->loginUser($this->user('admin'));
        $crawler = $this->browser->request('GET', '/licensing/staff');
        $action = $this->passwordAction($crawler, 'finance@zamcops.example');
        // Not for themselves
        self::assertCount(5, $crawler->filter('input[name=new_password]'));
        $token = $crawler->filter('input[name=_token]')->first()->attr('value');

        $this->browser->request('POST', $action, ['_token' => $token, 'new_password' => 'short']);
        $this->browser->followRedirect();
        self::assertSelectorTextContains('body', 'Not done');

        $this->browser->request('POST', $action, ['_token' => $token, 'new_password' => 'Another-Long-passw0rd!']);
        $this->browser->followRedirect();
        self::assertSelectorTextContains('body', 'The new password is set');
        self::assertCount(1, self::getContainer()->get(EntityManagerInterface::class)->getRepository(AuditEvent::class)->findBy(['action' => 'staff.password_set']));

        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($this->user('finance'), 'Another-Long-passw0rd!'));
    }

    public function testOnlyAnAdministratorSetsPasswords(): void
    {
        $this->browser->loginUser($this->user('finance'));
        $this->browser->request('GET', '/licensing/staff');
        self::assertResponseStatusCodeSame(403);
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

    private function passwordAction(Crawler $crawler, string $email): string
    {
        $card = $crawler->filter('form')->reduce(static fn (Crawler $form): bool => str_contains($form->text(), $email));

        return (string) $card->attr('action');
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
