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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\CompanyUser;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\FinanceBundle\Entity\AuditEvent;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\LicensingBundle\Action\EditTemplate;
use SolidInvoice\LicensingBundle\Entity\DocumentTemplate;
use SolidInvoice\LicensingBundle\Enum\DocumentKind;
use SolidInvoice\LicensingBundle\Form\Type\TemplateType;
use SolidInvoice\LicensingBundle\Service\DocumentTemplates;
use SolidInvoice\UserBundle\Entity\User;
use SolidInvoice\UserBundle\Test\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Test\Factories;
use function base64_encode;
use function file_get_contents;
use function sys_get_temp_dir;

#[CoversClass(EditTemplate::class)]
#[CoversClass(TemplateType::class)]
#[CoversClass(DocumentTemplates::class)]
final class TemplateEditorTest extends WebTestCase
{
    use EnsureApplicationInstalled;
    use Factories;

    private KernelBrowser $browser;

    private EntityManagerInterface $em;

    private User $user;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->user = UserFactory::createOne(['companies' => [$this->company]]);
        self::getContainer()->get(CompanySelector::class)->switchCompany($this->company->getId());
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->give(StaffRole::Administrator);
        $this->browser->loginUser($this->user);
    }

    public function testPublishingMakesANewVersionAndAnEarlierOneCanBeUsedAgain(): void
    {
        $this->publish('licence', ['title' => 'MUSIC LICENCE', 'primary_colour' => '#123456']);
        self::assertResponseRedirects('/licensing/templates');
        $this->publish('licence', ['title' => 'SECOND']);

        $current = $this->current(DocumentKind::Licence);
        self::assertSame(2, $current->getVersion());
        self::assertSame('SECOND', $current->getSettings()['title']);
        self::assertSame('#123456', $current->getSettings()['primary_colour']);
        self::assertNotNull($this->em->getRepository(AuditEvent::class)->findOneBy(['action' => 'template.published']));
        // The receipts were left alone.
        self::assertSame(0, $this->current(DocumentKind::Receipt)->getVersion());

        // Publishing what is in use already changes nothing.
        $this->publish('licence', []);
        $this->browser->followRedirect();
        self::assertSelectorTextContains('body', 'Nothing was changed');
        self::assertSame(2, $this->current(DocumentKind::Licence)->getVersion());

        $this->browser->request(Request::METHOD_GET, '/licensing/templates/licence?version=1');
        self::assertSelectorTextContains('body', 'You opened version 1');
        self::assertInputValueSame('template[title]', 'MUSIC LICENCE');
        $this->browser->submitForm('Publish');
        self::assertSame(3, $this->current(DocumentKind::Licence)->getVersion());
        self::assertSame('MUSIC LICENCE', $this->current(DocumentKind::Licence)->getSettings()['title']);

        $this->browser->request(Request::METHOD_GET, '/licensing/templates/licence?version=0');
        self::assertInputValueSame('template[title]', 'CERTIFICATE OF LICENSE');
        $this->browser->request(Request::METHOD_GET, '/licensing/templates/licence?version=9');
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheOrganisationCanBeChangedOnAllDocumentsAtOnce(): void
    {
        $this->publish('receipt', ['title' => 'PAID', 'address' => "New House\nLusaka", 'tel' => '+260 1', 'everywhere' => true]);

        foreach (DocumentKind::cases() as $kind) {
            self::assertSame("New House\nLusaka", $this->current($kind)->getSettings()['address']);
        }

        self::assertSame('PAID', $this->current(DocumentKind::Receipt)->getSettings()['title']);
        self::assertSame('PARTIAL RECEIPT', $this->current(DocumentKind::PartialReceipt)->getSettings()['title']);
        self::assertSame('#0a1628', $this->current(DocumentKind::Licence)->getSettings()['primary_colour']);
    }

    public function testThePreviewShowsWhatIsTypedWithoutSavingIt(): void
    {
        $form = $this->form('partial_receipt', ['title' => 'DEPOSIT', 'footer' => 'Still to pay: {{balance}} <b>now</b>']);
        $this->browser->request(Request::METHOD_POST, '/licensing/templates/partial_receipt/preview', $form->getPhpValues());

        self::assertResponseIsSuccessful();
        $html = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('DEPOSIT', $html);
        self::assertStringContainsString('500.00 &lt;b&gt;now', $html);
        self::assertStringContainsString('Sample Client Limited', $html);
        self::assertSame(0, $this->current(DocumentKind::PartialReceipt)->getVersion());

        $this->browser->request(Request::METHOD_POST, '/licensing/templates/partial_receipt/preview', $form->getPhpValues() + ['pdf' => '1']);
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        self::assertStringStartsWith('%PDF', (string) $this->browser->getResponse()->getContent());
    }

    public function testAPictureIsKeptWithTheVersionUntilItIsRemoved(): void
    {
        $logo = __DIR__ . '/../../../CoreBundle/Resources/branding/logo.png';
        $this->submit('licence', ['signature_url' => $logo]);
        self::assertSame('data:image/png;base64,' . base64_encode((string) file_get_contents($logo)), $this->current(DocumentKind::Licence)->getSettings()['signature_url']);

        $this->publish('licence', ['title' => 'NEXT']);
        self::assertStringStartsWith('data:image/png', $this->current(DocumentKind::Licence)->getSettings()['signature_url']);

        $this->publish('licence', ['signature_url_remove' => true]);
        self::assertSame('', $this->current(DocumentKind::Licence)->getSettings()['signature_url']);

        $script = sys_get_temp_dir() . '/zamcops-logo.svg';
        new Filesystem()->dumpFile($script, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $this->submit('licence', ['logo_url' => $script]);
        new Filesystem()->remove($script);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(3, $this->current(DocumentKind::Licence)->getVersion());
    }

    /**
     * @param array<string, string> $values
     */
    #[DataProvider('mistakes')]
    public function testAMistakeIsExplainedAndNothingIsPublished(array $values, string $message): void
    {
        $this->publish('licence', $values);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', $message);
        self::assertSame(0, $this->current(DocumentKind::Licence)->getVersion());
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function mistakes(): iterable
    {
        yield 'a placeholder this document does not have' => [['footer' => 'Pay {{balance}}'], 'The wording uses {{balance}}'];
        yield 'no title' => [['title' => ''], 'This value should not be blank'];
        yield 'more than fits on the page' => [['body' => str_repeat('WWWWWWW ', 74), 'footer' => str_repeat('WWWWWWW ', 31)], 'no longer fits on one page'];
        yield 'more text than there is room for' => [['body' => str_repeat('licence ', 100)], 'too long'];
    }

    public function testOnlyAnAdministratorChangesTemplates(): void
    {
        $this->give(StaffRole::ChiefLicensingOfficer, StaffRole::Issuer);
        $this->browser->request(Request::METHOD_GET, '/licensing/templates');
        self::assertResponseStatusCodeSame(403);
        $this->browser->request(Request::METHOD_POST, '/licensing/templates/licence/preview');
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @param array<string, string|bool> $values
     */
    private function publish(string $kind, array $values): void
    {
        $this->browser->submit($this->form($kind, $values));
    }

    /**
     * @param array<string, string> $files
     */
    private function submit(string $kind, array $files): void
    {
        $form = $this->form($kind, []);

        foreach ($files as $field => $path) {
            $input = $form['template[' . $field . ']'];
            self::assertInstanceOf(FileFormField::class, $input);
            $input->upload($path);
        }

        $this->browser->submit($form);
    }

    /**
     * @param array<string, string|bool> $values
     */
    private function form(string $kind, array $values): Form
    {
        $crawler = $this->browser->request(Request::METHOD_GET, '/licensing/templates/' . $kind);
        self::assertResponseIsSuccessful();
        $fields = [];

        foreach ($values as $field => $value) {
            $fields['template[' . $field . ']'] = $value;
        }

        return $crawler->selectButton('Publish')->form($fields);
    }

    private function current(DocumentKind $kind): DocumentTemplate
    {
        $this->em->clear();

        return self::getContainer()->get(DocumentTemplates::class)->current($kind);
    }

    private function give(StaffRole ...$roles): void
    {
        $membership = $this->em->getRepository(CompanyUser::class)->findOneBy(['user' => $this->user->getId()]);
        self::assertInstanceOf(CompanyUser::class, $membership);
        $membership->setStaffRoles(array_values($roles));
        $this->em->flush();
    }
}
