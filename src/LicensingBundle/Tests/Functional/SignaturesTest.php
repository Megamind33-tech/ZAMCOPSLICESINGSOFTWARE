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

use PHPUnit\Framework\Attributes\CoversClass;
use SolidInvoice\CoreBundle\Branding\BrandImage;
use SolidInvoice\CoreBundle\Test\LiveComponentTest;
use SolidInvoice\LicensingBundle\Enum\DocumentKind;
use SolidInvoice\LicensingBundle\Service\DocumentRenderer;
use SolidInvoice\LicensingBundle\Service\DocumentTemplates;
use SolidInvoice\LicensingBundle\Service\DocumentValues;
use SolidInvoice\LicensingBundle\Service\Signatures;
use SolidInvoice\SettingsBundle\SystemConfig;
use SolidInvoice\SettingsBundle\Twig\Components\Settings;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use function substr_count;

#[CoversClass(Signatures::class)]
final class SignaturesTest extends LiveComponentTest
{
    public function testAnUploadedSignatureIsPrintedOnTheLicence(): void
    {
        $picture = 'data:image/png;base64,' . BrandImage::Icon->base64();

        self::assertStringNotContainsString($picture, $this->licence());

        $component = $this->createLiveComponent(name: Settings::class, client: $this->client)->actingAs($this->getUser());
        $component->set('section', 'licensing');
        // As the browser sends it: nested by form field, which TestLiveComponent::call() cannot type.
        $settings = $component->component();
        self::assertInstanceOf(Settings::class, $settings);
        $settings->save(new Request(files: ['settings' => ['signatures' => [
            'general_manager' => new UploadedFile(__DIR__ . '/../../../CoreBundle/Resources/branding/icon.png', 'gm.png', test: true),
        ]]]));

        self::assertSame('png|' . BrandImage::Icon->base64(), self::getContainer()->get(SystemConfig::class)->get('licensing/signatures/general_manager'));
        $licence = $this->licence();

        self::assertSame(1, substr_count($licence, $picture));
        // A square picture stays square in the 40mm by 16mm space.
        self::assertStringContainsString($picture . '" style="width:16mm;height:16mm', $licence);
    }

    private function licence(): string
    {
        $container = self::getContainer();

        return $container->get(DocumentRenderer::class)->render(
            $container->get(DocumentTemplates::class)->current(DocumentKind::Licence),
            $container->get(DocumentValues::class)->sample(DocumentKind::Licence),
        );
    }
}
