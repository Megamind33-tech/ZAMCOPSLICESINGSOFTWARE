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
use SolidInvoice\ApiBundle\ApiTokenManager;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Repository\ClientRepository;
use SolidInvoice\ClientBundle\Test\Factory\ClientFactory;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Doctrine\Filter\OwnClientsFilter;
use SolidInvoice\CoreBundle\Entity\CompanyUser;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\CoreBundle\Security\OwnClients;
use SolidInvoice\FinanceBundle\Entity\AuditEvent;
use SolidInvoice\FinanceBundle\Entity\PaymentVerification;
use SolidInvoice\FinanceBundle\Entity\Reversal;
use SolidInvoice\FinanceBundle\Enum\VerificationMethod;
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\InvoiceBundle\Test\Factory\InvoiceFactory;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidInvoice\LicensingBundle\Service\LicensingWorkflow;
use SolidInvoice\NotificationBundle\Notification\NotificationManager;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidInvoice\PaymentBundle\Notification\PaymentReceivedNotification;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentFactory;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentMethodFactory;
use SolidInvoice\UserBundle\Entity\User;
use SolidInvoice\UserBundle\Test\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mime\Email;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use function array_values;
use function count;
use function sort;

/**
 * An officer sees their own clients and what they collected, by whichever way they look.
 */
#[Group('functional')]
final class OwnClientsTest extends WebTestCase
{
    use EnsureApplicationInstalled;

    private KernelBrowser $browser;

    private EntityManagerInterface $em;

    private User $mary;

    private User $john;

    private Client $lodge;

    private Client $tavern;

    private Payment $lodgePayment;

    private Payment $tavernPayment;

    private Invoice $tavernInvoice;

    private int $count = 0;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $_SERVER['SOLIDINVOICE_SINGLE_OFFICE'] = '1';
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->mary = $this->person('Mary', StaffRole::Assessor);
        $this->john = $this->person('John', StaffRole::Assessor);
        $this->lodge = $this->client('Mosi Lodge', $this->mary);
        $this->tavern = $this->client('Kafue Tavern', $this->john);
        $this->lodgePayment = $this->payment($this->lodge, 1_500_000);
        $this->tavernPayment = $this->payment($this->tavern, 700_000);
        $this->tavernInvoice = InvoiceFactory::createOne(['company' => $this->company, 'client' => $this->tavern, 'status' => InvoiceStatus::Pending, 'due' => new DateTimeImmutable('+30 days'), 'archived' => null, 'invoiceId' => 'INV-TAVERN']);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['SOLIDINVOICE_SINGLE_OFFICE'], $_ENV['SOLIDINVOICE_SINGLE_OFFICE']);
        parent::tearDown();
    }

    public function testAnOfficerSeesTheirOwnClientsAndCollections(): void
    {
        $this->em->persist(new Reversal('ZAM-REV-1', $this->lodgePayment, null, BigInteger::of(200_000), 'USD', 'Bounced', 'r1', 'x', 'Test', 'y', 'Other', new DateTimeImmutable('2026-01-05')));
        $this->em->flush();
        $this->browser->loginUser($this->mary);

        foreach (['/dashboard', '/licensing/officers'] as $page) {
            $this->browser->request('GET', $page);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('.page-body', '13,000.00');
            self::assertSelectorTextNotContains('.page-body', '7,000.00');
            self::assertSelectorTextNotContains('.page-body', '20,000.00');
        }

        self::assertSelectorTextContains('.page-body', 'Mosi Lodge');
        self::assertSelectorNotExists('.page-body input[type=checkbox]');
        $this->request('GET', '/licensing/officers/' . $this->john->getId()->toBase58(), 403);
        $this->request('POST', '/licensing/officers', 403);
        $this->request('GET', '/profile/exports', 403);
    }

    public function testAnotherOfficersRecordsAreNowhere(): void
    {
        $this->browser->loginUser($this->mary);

        foreach (['/clients/', '/invoices/', '/payments/', '/licensing/payments', '/licensing/applications', '/licensing/applications/new', '/dashboard', '/licensing/officers'] as $page) {
            $this->request('GET', $page, 200);
            self::assertStringNotContainsString('Kafue Tavern', (string) $this->browser->getResponse()->getContent(), $page);
        }

        foreach (['client_grid', 'invoice_grid', 'payments_grid', 'licensing_payments_grid'] as $grid) {
            foreach ([[$this->mary, false], [$this->john, true]] as [$user, $listed]) {
                $this->browser->loginUser($user);
                $this->request('GET', '/datagrid/export?format=csv&grid=' . $grid, 200);
                self::assertSame($listed, str_contains((string) $this->browser->getResponse()->getContent(), 'Kafue Tavern'), $grid);
            }
        }

        $this->browser->loginUser($this->mary);
        $application = $this->application($this->tavern);

        foreach ([
            '/clients/view/' . $this->id($this->tavern),
            '/clients/edit/' . $this->id($this->tavern),
            '/invoices/view/' . $this->id($this->tavernInvoice),
            '/licensing/payments/' . $this->id($this->tavernPayment),
            '/licensing/applications/' . $this->id($application),
        ] as $page) {
            $this->request('GET', $page, 404);
        }

        $this->request('GET', '/clients/view/' . $this->id($this->lodge), 200);
        $this->request('GET', '/licensing/payments/' . $this->id($this->lodgePayment), 200);

        // A page that is open to the public is no more closed to staff.
        $this->request('GET', '/view/invoice/' . $this->tavernInvoice->getUuid(), 302);
    }

    public function testTheApiFollowsTheSameRule(): void
    {
        [$token, $john, $grace] = [$this->token($this->mary), $this->token($this->john), $this->token($this->person('Grace', StaffRole::GeneralManager))];
        self::assertSame(['Mosi Lodge'], $this->apiClients($token));
        self::assertSame(['Kafue Tavern'], $this->apiClients($john));
        self::assertSame(['Kafue Tavern', 'Mosi Lodge'], $this->apiClients($grace));

        foreach (['/api/invoices/' . $this->tavernInvoice->getId(), '/api/clients/' . $this->tavern->getId(), '/api/payments/' . $this->tavernPayment->getId()] as $path) {
            foreach ([[$token, 404], [$john, 200]] as [$key, $status]) {
                $this->em->clear();
                $this->browser->request('GET', $path, server: ['HTTP_X_API_TOKEN' => $key, 'HTTP_ACCEPT' => 'application/json']);
                self::assertResponseStatusCodeSame($status, $path);
            }
        }

        $this->em->clear();
        $this->browser->request('PATCH', '/api/clients/' . $this->tavern->getId(), server: ['HTTP_X_API_TOKEN' => $token, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/merge-patch+json'], content: '{"name": "Mine now"}');
        self::assertResponseStatusCodeSame(404);
        $this->browser->request('GET', '/api/clients/' . $this->tavern->getId() . '/invoices', server: ['HTTP_X_API_TOKEN' => $token, 'HTTP_ACCEPT' => 'application/json']);
        self::assertStringNotContainsString('INV-TAVERN', (string) $this->browser->getResponse()->getContent());
        $this->browser->request('GET', '/api/payments', server: ['HTTP_X_API_TOKEN' => $token, 'HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString((string) $this->tavernPayment->getId(), (string) $this->browser->getResponse()->getContent());
    }

    public function testApproversAndIssuersAlsoSeeWhatWaitsForThem(): void
    {
        $approver = $this->person('Alice', StaffRole::Approver);
        $issuer = $this->person('Ian', StaffRole::Issuer);
        $submitted = $this->application($this->lodge);
        $assessed = $this->application($this->tavern);
        $flow = self::getContainer()->get(LicensingWorkflow::class);
        $flow->assess($assessed, ['units' => 1, 'music_started' => false], true, 'Inspected', $this->actor($this->john));

        $sees = function (User $user, LicenceApplication $application, int $status): void {
            $this->browser->loginUser($user);
            $this->request('GET', '/licensing/applications/' . $this->id($application), $status);
        };
        $sees($approver, $submitted, 404);
        $sees($approver, $assessed, 200);
        $sees($issuer, $assessed, 404);
        $sees($this->mary, $submitted, 200);
        $sees($this->mary, $assessed, 404);

        // The approver decides, and still sees what they decided.
        OwnClientsFilter::enableFor($this->em, $approver, [StaffRole::Approver]);
        $assessed = $this->em->find(LicenceApplication::class, $assessed->getId());
        self::assertInstanceOf(LicenceApplication::class, $assessed);
        $flow->decide($assessed, true, 'Good', $this->actor($approver));
        $sees($approver, $assessed, 200);
        $sees($issuer, $assessed, 200);
        $sees($issuer, $submitted, 404);
        $sees($this->person('Abel', StaffRole::Approver), $assessed, 404);
    }

    public function testWhoeverRegistersAClientLooksAfterThem(): void
    {
        $this->signIn($this->mary);
        self::assertTrue($this->mary->getId()->equals($this->client('New Bar', null)->getOfficerId()));
        $this->signIn($this->person('Fay', StaffRole::Finance));
        self::assertNull($this->client('Other Bar', null)->getOfficerId());

        // The name of a client of another officer is taken all the same.
        OwnClientsFilter::enableFor($this->em, $this->mary, [StaffRole::Assessor]);
        $clients = self::getContainer()->get(ClientRepository::class);
        self::assertNull($clients->findOneBy(['name' => 'Kafue Tavern']));
        self::assertInstanceOf(Client::class, $clients->findOneByNameIncludingArchived('Kafue Tavern'));
        self::assertCount(1, $clients->findOfAllOfficers(['name' => 'Kafue Tavern']));
        self::assertTrue($this->em->getFilters()->isEnabled(OwnClientsFilter::NAME));
    }

    public function testManagementSeesEveryOfficerAndHandsClientsOver(): void
    {
        $this->client('Nobody\'s Bar', null);
        $chief = $this->person('Chanda', StaffRole::ChiefLicensingOfficer);

        foreach ([[$this->person('Grace', StaffRole::GeneralManager), 403], [$this->person('Fay', StaffRole::Finance), 403], [$chief, 302]] as [$user, $status]) {
            $this->browser->loginUser($user);
            $this->browser->request('GET', '/licensing/officers');
            self::assertSelectorTextContains('tfoot', '22,000.00');
            self::assertSelectorTextContains('tbody', 'Mary');
            self::assertSelectorTextContains('tbody', '7,000.00');
            self::assertSelectorTextContains('tbody', 'No officer yet');
            $this->browser->request('GET', '/licensing/officers/' . $this->john->getId()->toBase58());
            self::assertSelectorTextContains('tbody', 'Kafue Tavern');
            self::assertSelectorCount(302 === $status ? 1 : 0, 'tbody input[type=checkbox]');
            $this->browser->request('POST', '/licensing/officers/' . $this->john->getId()->toBase58(), [
                'clients' => [$this->id($this->tavern)],
                'officer' => $this->mary->getId()->toBase58(),
                '_token' => $this->browser->getCrawler()->filter('input[name=_token]')->attr('value'),
            ]);
            self::assertResponseStatusCodeSame($status);
        }

        // Nobody is left there, and that is no error.
        $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        $this->request('GET', '/licensing/officers/' . $this->john->getId()->toBase58(), 200);
        $this->request('GET', '/licensing/officers/nobody', 200);

        $this->em->clear();
        self::assertSame(1, $this->em->getRepository(AuditEvent::class)->count(['action' => 'client.officer_changed']));

        $this->browser->loginUser($this->mary);
        $this->browser->request('GET', '/licensing/officers');
        self::assertSelectorTextContains('.page-body', '22,000.00');
        $this->browser->loginUser($this->john);
        $this->request('GET', '/clients/view/' . $this->id($this->tavern), 404);
    }

    public function testAnOfficerHearsAboutTheirOwnClientsOnly(): void
    {
        $manager = $this->person('Grace', StaffRole::GeneralManager);
        $own = self::getContainer()->get(OwnClients::class);
        self::assertTrue($own->looksAfter($this->john, $this->tavern));
        self::assertFalse($own->looksAfter($this->mary, $this->tavern));

        $before = count(self::getMailerMessages());
        self::getContainer()->get(NotificationManager::class)->sendNotification(new PaymentReceivedNotification(['payment' => $this->tavernPayment]));
        $to = [];

        foreach (self::getMailerMessages() as $index => $message) {
            if ($index >= $before && $message instanceof Email) {
                $to[$message->getTo()[0]->getAddress()] = true;
            }
        }

        self::assertArrayHasKey((string) $this->john->getEmail(), $to);
        self::assertArrayHasKey((string) $manager->getEmail(), $to);
        self::assertArrayNotHasKey((string) $this->mary->getEmail(), $to);
    }

    private function person(string $name, StaffRole ...$roles): User
    {
        $user = UserFactory::createOne(['firstName' => $name, 'lastName' => 'Banda', 'totpSecret' => 'JBSWY3DPEHPK3PXP', 'enabled' => true, 'verified' => true, 'companies' => [$this->company]]);
        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
        $membership = $this->em->getRepository(CompanyUser::class)->findOneBy(['user' => $user->getId()]);
        self::assertInstanceOf(CompanyUser::class, $membership);
        $membership->setStaffRoles(array_values($roles));
        $this->em->flush();

        return $user;
    }

    private function client(string $name, ?User $officer): Client
    {
        return ClientFactory::createOne(['company' => $this->company, 'currencyCode' => 'USD', 'name' => $name, 'archived' => null, 'officerId' => $officer?->getId()]);
    }

    private function payment(Client $client, int $amount): Payment
    {
        $method = PaymentMethodFactory::createOne(['company' => $this->company, 'name' => 'Bank ' . ++$this->count, 'gatewayName' => 'bank_' . $this->count, 'factoryName' => 'offline', 'internal' => true, 'enabled' => true]);
        $payment = PaymentFactory::createOne(['company' => $this->company, 'client' => $client, 'method' => $method, 'totalAmount' => $amount, 'currencyCode' => 'USD', 'status' => PaymentStatus::Captured, 'completed' => new DateTimeImmutable('2026-01-01')]);
        $this->em->persist(new PaymentVerification($payment, VerificationMethod::BankStatement, 'STMT', 'x', 'Test', new DateTimeImmutable('2026-01-01')));
        $this->em->flush();

        return $payment;
    }

    private function application(Client $client): LicenceApplication
    {
        $type = new LicenceType('T' . ++$this->count, 'Type', 'USD', BigInteger::of(100), BigInteger::zero(), 12, 'vehicle');
        $this->em->persist($type);
        $this->em->flush();
        $client = $this->em->find(Client::class, $client->getId());
        self::assertInstanceOf(Client::class, $client);
        $flow = self::getContainer()->get(LicensingWorkflow::class);
        $application = $flow->apply($client, $type, ['units' => 1, 'music_started' => false], $this->actor($this->john));
        $flow->submit($application, $this->actor($this->john));

        return $application;
    }

    private function actor(User $user): Actor
    {
        return new Actor($user->getId()->toBase58(), (string) $user->getFirstName());
    }

    private function request(string $method, string $page, int $status): void
    {
        // As in real life, where each request starts with nothing loaded.
        $this->em->clear();
        $this->browser->request($method, $page);
        self::assertResponseStatusCodeSame($status, $page);
    }

    private function id(Client | Invoice | Payment | LicenceApplication $record): string
    {
        return (string) $record->getId()?->toBase58();
    }

    private function signIn(User $user): void
    {
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    private function token(User $user): string
    {
        return self::getContainer()->get(ApiTokenManager::class)->getOrCreate($user, 'Test')->plaintext;
    }

    /**
     * @return list<string>
     */
    private function apiClients(string $token): array
    {
        $this->browser->request('GET', '/api/clients', server: ['HTTP_X_API_TOKEN' => $token, 'HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        /** @var list<array{name: string}> $clients */
        $clients = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $names = array_column($clients, 'name');
        sort($names);

        return $names;
    }
}
