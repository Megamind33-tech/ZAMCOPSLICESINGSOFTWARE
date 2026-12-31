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

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Exception\ToolCallException;
use PHPUnit\Framework\Attributes\Group;
use SolidInvoice\ApiBundle\ApiTokenManager;
use SolidInvoice\ClientBundle\DataGrid\ClientGrid;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Mcp\ClientWriteTools;
use SolidInvoice\ClientBundle\Test\Factory\ClientFactory;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\CompanyUser;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\DashboardBundle\Mcp\AnalyticsTools;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\InvoiceBundle\DataGrid\InvoiceGrid;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\InvoiceBundle\Mcp\InvoiceWriteTools;
use SolidInvoice\InvoiceBundle\Test\Factory\InvoiceFactory;
use SolidInvoice\McpBundle\Security\McpOAuthAuthenticator;
use SolidInvoice\McpBundle\Security\McpScope;
use SolidInvoice\PaymentBundle\Mcp\PaymentWriteTools;
use SolidInvoice\UserBundle\Entity\User;
use SolidInvoice\UserBundle\Test\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use function array_values;
use function iterator_to_array;
use function json_encode;

/**
 * Everybody on the staff raises invoices. Only Finance changes them and the payments, whichever way it is tried.
 */
#[Group('functional')]
final class BillingAccessTest extends WebTestCase
{
    use EnsureApplicationInstalled;

    private KernelBrowser $browser;

    private Invoice $invoice;

    private Client $client;

    private User $officer;

    private User $finance;

    /** @var array<string, string> */
    private array $tokens;

    protected function setUp(): void
    {
        $this->officer = $this->person(StaffRole::Assessor, StaffRole::Issuer, StaffRole::Approver);
        $this->finance = $this->person(StaffRole::Finance);
        $this->client = ClientFactory::createOne(['company' => $this->company, 'currencyCode' => 'USD', 'name' => 'Mosi Lodge', 'archived' => null, 'officerId' => $this->officer->getId()]);
        $this->invoice = InvoiceFactory::createOne(['company' => $this->company, 'client' => $this->client, 'status' => InvoiceStatus::Pending, 'due' => new DateTimeImmutable('+30 days'), 'archived' => null]);

        $this->tokens = [$this->officer->getEmail() => $this->tokenOf($this->officer), $this->finance->getEmail() => $this->tokenOf($this->finance)];

        self::ensureKernelShutdown();
        $_SERVER['SOLIDINVOICE_SINGLE_OFFICE'] = '1';
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
    }

    protected function tearDown(): void
    {
        unset($_SERVER['SOLIDINVOICE_SINGLE_OFFICE'], $_ENV['SOLIDINVOICE_SINGLE_OFFICE']);
        parent::tearDown();
    }

    public function testThePagesThatChangeInvoicesAreForFinance(): void
    {
        $id = $this->invoice->getId()?->toBase58();
        $pages = ['/invoices/edit/' . $id, '/invoices/clone/' . $id, '/invoices/action/cancel/' . $id, '/payments/create/' . $this->invoice->getUuid()];

        $this->browser->loginUser($this->officer);

        foreach ($pages as $page) {
            $this->browser->request(Request::METHOD_GET, $page);
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, $page);
        }

        $this->browser->request(Request::METHOD_POST, '/clients/delete/' . $this->client->getId()?->toBase58());
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // They still see the invoice, without what they may not do.
        foreach (['/invoices/view/' . $id, '/invoices/', '/payments/', '/dashboard', '/clients/view/' . $this->client->getId()?->toBase58()] as $page) {
            $crawler = $this->browser->request(Request::METHOD_GET, $page);
            self::assertResponseIsSuccessful($page);
            self::assertSame([], $crawler->filter('a[href*="/invoices/edit"], a[href*="/invoices/clone"], a[href*="/invoices/action"], a[href*="/payments/create"], a[data-bs-target="#delete-client-modal"]')->extract(['href']), $page);
        }

        // Raising a new invoice is their job.
        foreach (['/invoices/create?other=1', '/licensing/invoices/new'] as $page) {
            $this->browser->request(Request::METHOD_GET, $page);
            self::assertResponseIsSuccessful($page);
        }

        $this->browser->loginUser($this->finance);

        foreach (['/invoices/create?other=1', '/payments/create/' . $this->invoice->getUuid()] as $page) {
            $this->browser->request(Request::METHOD_GET, $page);
            self::assertResponseIsSuccessful($page);
        }

        $crawler = $this->browser->request(Request::METHOD_GET, '/invoices/view/' . $id);
        self::assertGreaterThan(0, $crawler->filter('a[href*="/invoices/edit"]')->count());
    }

    public function testAClientStillPaysWithoutSigningIn(): void
    {
        $this->browser->request(Request::METHOD_GET, '/payments/create/' . $this->invoice->getUuid());
        self::assertNotSame(Response::HTTP_FORBIDDEN, $this->browser->getResponse()->getStatusCode());
        self::assertStringNotContainsString('/login', (string) $this->browser->getResponse()->headers->get('Location'));
    }

    public function testTheListsOnlyOfferDeletingToFinance(): void
    {
        foreach ([[$this->officer, 0, 1], [$this->finance, 2, 2]] as [$user, $invoices, $clients]) {
            $this->signIn($user);
            self::assertCount($invoices, iterator_to_array(self::getContainer()->get(InvoiceGrid::class)->batchActions(), false));
            // Archiving a client is open to everyone.
            self::assertCount($clients, iterator_to_array(self::getContainer()->get(ClientGrid::class)->batchActions(), false));
        }
    }

    public function testTheApiFollowsTheSameRule(): void
    {
        $iri = '/api/invoices/' . $this->invoice->getId();
        $mutation = (string) json_encode(['query' => 'mutation { deleteInvoice(input: {id: "' . $iri . '"}) { invoice { id } } }']);

        $this->api($this->officer, Request::METHOD_GET, $iri);
        self::assertResponseIsSuccessful();
        $this->api($this->officer, Request::METHOD_DELETE, $iri);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->api($this->officer, Request::METHOD_POST, '/api/invoices');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->api($this->officer, Request::METHOD_DELETE, '/api/clients/' . $this->client->getId());
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->api($this->officer, Request::METHOD_POST, '/api/graphql', $mutation);
        self::assertStringContainsString('errors', (string) $this->browser->getResponse()->getContent());
        self::assertTrue($this->invoiceExists());

        $this->api($this->finance, Request::METHOD_POST, '/api/graphql', $mutation);
        self::assertStringNotContainsString('errors', (string) $this->browser->getResponse()->getContent());
        self::assertFalse($this->invoiceExists());
    }

    public function testConnectedAssistantsFollowTheSameRule(): void
    {
        $this->signIn($this->officer);
        $request = Request::create('/_mcp', Request::METHOD_POST);
        $request->attributes->set(McpOAuthAuthenticator::ATTR_SCOPES, [McpScope::Write->value]);
        self::getContainer()->get(RequestStack::class)->push($request);

        $id = (string) $this->invoice->getId()?->toBase58();
        $refused = 0;

        foreach ([
            static fn () => self::getContainer()->get(InvoiceWriteTools::class)->applyInvoiceTransition($id, 'cancel'),
            static fn () => self::getContainer()->get(PaymentWriteTools::class)->recordPayment($id, '10.00', 'USD'),
            fn () => self::getContainer()->get(ClientWriteTools::class)->deleteClient((string) $this->client->getId()?->toBase58()),
        ] as $attempt) {
            try {
                $attempt();
            } catch (ToolCallException $e) {
                self::assertStringContainsString('Finance role', $e->getMessage());
                ++$refused;
            }
        }

        self::assertSame(3, $refused);
    }

    public function testConnectedAssistantsDoNotTellEverybodyWhatTheOfficeEarns(): void
    {
        $request = Request::create('/_mcp', Request::METHOD_POST);
        $request->attributes->set(McpOAuthAuthenticator::ATTR_SCOPES, [McpScope::Read->value]);
        self::getContainer()->get(RequestStack::class)->push($request);
        $tools = self::getContainer()->get(AnalyticsTools::class);
        $attempts = [$tools->getDashboardStats(...), $tools->getTotalOutstanding(...), $tools->getTotalOverdue(...), static fn () => $tools->getRevenueByPeriod('2026-01-01', '2026-12-31')];

        $this->signIn($this->finance);

        foreach ($attempts as $attempt) {
            $attempt();
        }

        $this->signIn($this->officer);
        // One client's balance is open to all staff.
        $tools->getTotalOutstanding((string) $this->client->getId());
        $refused = 0;

        foreach ($attempts as $attempt) {
            try {
                $attempt();
            } catch (ToolCallException $e) {
                self::assertStringContainsString('income figures', $e->getMessage());
                ++$refused;
            }
        }

        self::assertSame(4, $refused);
    }

    private function person(StaffRole ...$roles): User
    {
        $user = UserFactory::createOne(['totpSecret' => 'JBSWY3DPEHPK3PXP', 'companies' => [$this->company]]);
        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $membership = $em->getRepository(CompanyUser::class)->findOneBy(['user' => $user->getId()]);
        self::assertInstanceOf(CompanyUser::class, $membership);
        $membership->setStaffRoles(array_values($roles));
        $em->flush();

        return $user;
    }

    private function signIn(User $user): void
    {
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    private function tokenOf(User $user): string
    {
        return self::getContainer()->get(ApiTokenManager::class)->getOrCreate($user, 'Test')->plaintext;
    }

    private function api(User $user, string $method, string $path, string $body = '{}'): void
    {
        $this->browser->request($method, $path, server: ['HTTP_X_API_TOKEN' => $this->tokens[$user->getEmail()], 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => '/api/graphql' === $path ? 'application/json' : 'application/ld+json'], content: $body);
    }

    private function invoiceExists(): bool
    {
        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return $em->find(Invoice::class, $this->invoice->getId()) instanceof Invoice;
    }
}
