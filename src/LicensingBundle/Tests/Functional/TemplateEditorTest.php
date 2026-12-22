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

use const JSON_THROW_ON_ERROR;
use Closure;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SolidInvoice\CoreBundle\Branding\BrandImage;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\CompanyUser;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\FinanceBundle\Entity\AuditEvent;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\LicensingBundle\Action\EditTemplate;
use SolidInvoice\LicensingBundle\Action\ServeFont;
use SolidInvoice\LicensingBundle\Design\Design;
use SolidInvoice\LicensingBundle\Design\Fonts;
use SolidInvoice\LicensingBundle\Design\OriginalDesign;
use SolidInvoice\LicensingBundle\Entity\DocumentTemplate;
use SolidInvoice\LicensingBundle\Enum\DocumentKind;
use SolidInvoice\LicensingBundle\Form\Type\TemplateType;
use SolidInvoice\LicensingBundle\Service\DocumentPdf;
use SolidInvoice\LicensingBundle\Service\DocumentRenderer;
use SolidInvoice\LicensingBundle\Service\DocumentTemplates;
use SolidInvoice\LicensingBundle\Service\DocumentValues;
use SolidInvoice\UserBundle\Entity\User;
use SolidInvoice\UserBundle\Test\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Test\Factories;
use function array_column;
use function array_filter;
use function array_map;
use function array_values;
use function base64_encode;
use function is_string;
use function json_decode;
use function json_encode;
use function str_contains;

#[CoversClass(EditTemplate::class)]
#[CoversClass(ServeFont::class)]
#[CoversClass(Design::class)]
#[CoversClass(Fonts::class)]
#[CoversClass(OriginalDesign::class)]
#[CoversClass(DocumentRenderer::class)]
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
        $this->publish('licence', fn (array $design): array => $this->reword($design, 'CERTIFICATE OF LICENSE', 'MUSIC LICENCE'));
        self::assertResponseRedirects('/licensing/templates');
        $this->publish('licence', function (array $design): array {
            $design['background']['colour'] = '#123456';

            return $this->reword($design, 'MUSIC LICENCE', 'SECOND');
        });

        self::assertSame(2, $this->current(DocumentKind::Licence)->getVersion());
        $page = $this->page(DocumentKind::Licence);
        self::assertStringContainsString('SECOND', $page);
        self::assertStringContainsString('background-color:#123456', $page);
        self::assertNotNull($this->em->getRepository(AuditEvent::class)->findOneBy(['action' => 'template.published']));
        // The receipts were left alone.
        self::assertSame(0, $this->current(DocumentKind::Receipt)->getVersion());

        // Publishing what is in use already changes nothing.
        $this->publish('licence');
        $this->browser->followRedirect();
        self::assertSelectorTextContains('body', 'Nothing was changed');
        self::assertSame(2, $this->current(DocumentKind::Licence)->getVersion());

        $this->browser->request(Request::METHOD_GET, '/licensing/templates/licence?version=1');
        self::assertSelectorTextContains('body', 'You opened version 1');
        $this->browser->submitForm('Publish');
        self::assertSame(3, $this->current(DocumentKind::Licence)->getVersion());
        self::assertStringContainsString('MUSIC LICENCE', $this->page(DocumentKind::Licence));

        $crawler = $this->browser->request(Request::METHOD_GET, '/licensing/templates/licence?version=0');
        self::assertStringContainsString('CERTIFICATE OF LICENSE', (string) $crawler->filter('[name="template[design]"]')->attr('value'));
        $this->browser->request(Request::METHOD_GET, '/licensing/templates/licence?version=9');
        self::assertResponseStatusCodeSame(404);
    }

    public function testOpeningAndPublishingTheOriginalDesignChangesNothing(): void
    {
        foreach (DocumentKind::cases() as $kind) {
            $this->publish($kind->value);
            self::assertSame(0, $this->current($kind)->getVersion());
        }
    }

    public function testADesignIsKeptForLaterWithoutBeingUsed(): void
    {
        // Half done: there is nothing on it yet.
        $form = $this->form('receipt', static fn (array $design): array => ['elements' => []] + $design);
        $this->browser->request(Request::METHOD_POST, '/licensing/templates/receipt', $form->getPhpValues() + ['keep' => '1']);

        self::assertResponseRedirects('/licensing/templates/receipt?version=1');
        $crawler = $this->browser->followRedirect();
        self::assertSelectorTextContains('body', 'saved but not published');
        self::assertStringContainsString('"elements":[]', (string) $crawler->filter('[name="template[design]"]')->attr('value'));
        self::assertSame(0, $this->current(DocumentKind::Receipt)->getVersion());
        self::assertNotNull($this->em->getRepository(AuditEvent::class)->findOneBy(['action' => 'template.saved']));

        // What is published next gets a number of its own.
        $this->publish('receipt', fn (array $design): array => $this->reword($design, 'RECEIPT', 'PAID'));
        self::assertSame(2, $this->current(DocumentKind::Receipt)->getVersion());
    }

    public function testTheOfficeCanBeChangedOnAllDocumentsAtOnce(): void
    {
        $this->publish('receipt', fn (array $design): array => $this->reword($design, 'RECEIPT', 'PAID'), ['address' => "New House\nLusaka", 'tel' => '+260 1', 'everywhere' => true]);

        foreach (DocumentKind::cases() as $kind) {
            self::assertSame("New House\nLusaka", $this->current($kind)->getSettings()['address']);
            self::assertStringContainsString('New House', $this->page($kind));
        }

        self::assertStringContainsString('PAID', $this->page(DocumentKind::Receipt));
        self::assertStringNotContainsString('PAID', $this->page(DocumentKind::Licence));
    }

    public function testTheSampleShowsWhatIsDrawnWithoutSavingIt(): void
    {
        $form = $this->form('partial_receipt', static fn (array $design): array => ['elements' => []] + $design);
        $this->browser->request(Request::METHOD_POST, '/licensing/templates/partial_receipt/preview', $form->getPhpValues());

        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        self::assertStringStartsWith('%PDF', (string) $this->browser->getResponse()->getContent());
        self::assertSame(0, $this->current(DocumentKind::PartialReceipt)->getVersion());
    }

    public function testEverythingThatCanBeDrawnIsPrinted(): void
    {
        $picture = 'data:image/png;base64,' . BrandImage::Logo->base64();
        $box = ['x' => 10, 'y' => 20, 'w' => 30, 'h' => 5];
        $this->publish('licence', static function (array $design) use ($picture, $box): array {
            $design['background'] = ['colour' => '#abcdef', 'image' => 'mine', 'opacity' => 0.4];
            $design['images'] = ['mine' => $picture, 'unused' => $picture];
            $design['elements'] = [
                ...$design['elements'],
                ['type' => 'text', 'text' => 'By <b>hand</b>', 'font' => 'greatvibes', 'colour' => '#fedcba'] + $box,
                ['type' => 'image', 'src' => 'mine', 'turn' => 30] + $box,
                ['type' => 'shape', 'shape' => 'ellipse', 'fill' => '#111111'] + $box,
                ['type' => 'text', 'text' => 'Sly', 'font' => 'x;position:fixed', 'colour' => 'red;top:0', 'x' => '1mm;z:1'] + $box,
                ['type' => 'script', 'text' => 'Unknown'] + $box,
                ['type' => 'image', 'src' => 'https://example.com/a.png'] + $box,
            ];

            return $design;
        });

        self::assertResponseRedirects();
        $page = $this->page(DocumentKind::Licence);
        self::assertStringContainsString('width:210mm;height:297mm;opacity:0.4', $page);
        self::assertStringContainsString('By &lt;b&gt;hand', $page);
        self::assertStringContainsString('font-family:greatvibes', $page);
        self::assertStringContainsString('left:10mm;top:20mm;width:30mm', $page);
        self::assertStringContainsString('<!--turn 30.000000 25.000000 22.500000-->', $page);
        self::assertStringContainsString('Sly', $page);
        self::assertStringNotContainsString('position:fixed', $page);
        self::assertStringNotContainsString('z:1', $page);
        self::assertStringNotContainsString('Unknown', $page);
        self::assertStringNotContainsString('example.com/a.png', $page);
        self::assertStringNotContainsString('unused', $this->current(DocumentKind::Licence)->getSettings()['design']);
        self::assertStringStartsWith('%PDF', self::getContainer()->get(DocumentPdf::class)->generate($page));
    }

    /**
     * @param Closure(array<string, mixed>): (array<string, mixed>|string) $change
     */
    #[DataProvider('mistakes')]
    public function testAMistakeIsExplainedAndNothingIsPublished(string $kind, Closure $change, string $message): void
    {
        $this->publish($kind, $change);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', $message);
        self::assertSame(0, $this->current(DocumentKind::from($kind))->getVersion());
    }

    /**
     * @return iterable<string, array{string, Closure(array<string, mixed>): (array<string, mixed>|string), string}>
     */
    public static function mistakes(): iterable
    {
        $without = static fn (string $what): Closure => static fn (array $design): array => ['elements' => array_values(array_filter($design['elements'], static fn (array $part): bool => ! str_contains((string) json_encode($part), $what)))] + $design;
        $with = static fn (array $part): Closure => static fn (array $design): array => ['elements' => [...$design['elements'], $part + ['x' => 1, 'y' => 1, 'w' => 50, 'h' => 5]]] + $design;

        yield 'a fact this document does not have' => ['licence', $with(['type' => 'text', 'text' => 'Pay {{balance}}']), 'The wording uses {{balance}}'];
        yield 'no client' => ['receipt', $without('{{client}}'), 'would not show the name of the client'];
        yield 'nothing to verify it with' => ['licence', static fn (array $design): array => $without('verification_code')($without('"qr"')($design)), 'would not show the QR code'];
        yield 'a part payment that looks like a receipt' => ['partial_receipt', $without('"part_payment"'), 'would not show the notice that this is a part payment'];
        yield 'an empty page' => ['receipt', $without('"id"'), 'would not show the document number, the name of the client'];
        yield 'a script for a picture' => ['licence', static fn (array $design): array => ['images' => ['a' => 'data:image/png;base64,' . base64_encode('<svg><script>alert(1)</script></svg>')]] + $design, 'A picture must be a PNG or JPEG'];
        yield 'not a design' => ['licence', static fn (): string => '{', 'This design cannot be read'];
    }

    public function testTheFontsAreServedAndNothingElse(): void
    {
        foreach (Fonts::FAMILIES as $family) {
            foreach ($family as $style => $file) {
                if ('name' !== $style) {
                    self::assertFileExists((string) Fonts::path($file));
                }
            }
        }

        $this->browser->request(Request::METHOD_GET, '/licensing/fonts/Montserrat_400Regular.ttf');
        self::assertResponseIsSuccessful();
        $this->browser->request(Request::METHOD_GET, '/licensing/fonts/LICENSE-Montserrat.txt');
        self::assertResponseStatusCodeSame(404);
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
     * @param Closure(array<string, mixed>): (array<string, mixed>|string)|null $change
     * @param array<string, string|bool>                                        $office
     */
    private function publish(string $kind, ?Closure $change = null, array $office = []): void
    {
        $this->browser->submit($this->form($kind, $change, $office));
    }

    /**
     * @param Closure(array<string, mixed>): (array<string, mixed>|string)|null $change
     * @param array<string, string|bool>                                        $office
     */
    private function form(string $kind, ?Closure $change = null, array $office = []): Form
    {
        $crawler = $this->browser->request(Request::METHOD_GET, '/licensing/templates/' . $kind);
        self::assertResponseIsSuccessful();
        $fields = [];

        foreach ($office as $field => $value) {
            $fields['template[' . $field . ']'] = $value;
        }

        if ($change instanceof Closure) {
            $design = $change(json_decode((string) $crawler->filter('[name="template[design]"]')->attr('value'), true, flags: JSON_THROW_ON_ERROR));
            $fields['template[design]'] = is_string($design) ? $design : json_encode($design, JSON_THROW_ON_ERROR);
        }

        return $crawler->selectButton('Publish')->form($fields);
    }

    /**
     * @param array<string, mixed> $design
     *
     * @return array<string, mixed>
     */
    private function reword(array $design, string $from, string $to): array
    {
        self::assertIsArray($design['elements']);
        self::assertContains($from, array_column($design['elements'], 'text'));
        $design['elements'] = array_map(static fn (array $part): array => $from === ($part['text'] ?? null) ? ['text' => $to] + $part : $part, $design['elements']);

        return $design;
    }

    private function page(DocumentKind $kind): string
    {
        return new DocumentRenderer()->render($this->current($kind), self::getContainer()->get(DocumentValues::class)->sample($kind));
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
