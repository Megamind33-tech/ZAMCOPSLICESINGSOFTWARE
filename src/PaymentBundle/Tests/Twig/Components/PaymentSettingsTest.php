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

namespace SolidInvoice\PaymentBundle\Tests\Twig\Components;

use Doctrine\Bundle\DoctrineBundle\Registry;
use PHPUnit\Framework\Attributes\DataProvider;
use SolidInvoice\CoreBundle\Test\LiveComponentTest;
use SolidInvoice\PaymentBundle\Entity\PaymentMethod;
use SolidInvoice\PaymentBundle\Factory\PaymentFactories;
use SolidInvoice\PaymentBundle\Twig\Components\PaymentSettings;

final class PaymentSettingsTest extends LiveComponentTest
{
    #[DataProvider('paymentMethodsProvider')]
    public function testRenderPaymentSettings(string $method): void
    {
        $component = $this->createLiveComponent(
            name: PaymentSettings::class,
            data: ['method' => $method],
            client: $this->client,
        )->actingAs($this->getUser());

        $this->assertMatchesHtmlSnapshot($this->replaceChecksum($component->render()->toString()));
    }

    public function testSavePaymentSettings(): void
    {
        $this->csrfTokenManager
            ->method('isTokenValid')
            ->willReturn(true);

        /** @var Registry $doctrine */
        $doctrine = self::getContainer()->get('doctrine');

        $paymentMethodRepository = $doctrine->getRepository(PaymentMethod::class);

        $component = $this->createLiveComponent(
            name: PaymentSettings::class,
            data: ['method' => 'cash'],
            client: $this->client,
        )->actingAs($this->getUser());

        $paymentMethod = $paymentMethodRepository->findOneBy(['gatewayName' => 'cash']);
        self::assertInstanceOf(PaymentMethod::class, $paymentMethod);

        self::assertSame('Cash', $paymentMethod->getName());
        self::assertTrue($paymentMethod->isEnabled());

        $component->set('payment_methods', [
            'name' => 'Test Cash',
            'config' => [],
            'enabled' => false,
        ])->call('save');

        // Gateway name should NOT change for existing payment methods
        $paymentMethod = $paymentMethodRepository->findOneBy(['gatewayName' => 'cash']);
        self::assertInstanceOf(PaymentMethod::class, $paymentMethod);

        self::assertSame('Test Cash', $paymentMethod->getName());

        self::assertSame('cash', $paymentMethod->getGatewayName()); // Gateway name preserved
        self::assertFalse($paymentMethod->isEnabled());

        $this->assertMatchesHtmlSnapshot($this->replaceChecksum($component->render()->toString()));

        $component = $this->createLiveComponent(
            name: PaymentSettings::class,
            data: ['method' => 'cash'], // Use original gateway name
            client: $this->client,
        )->actingAs($this->getUser());

        $this->assertMatchesHtmlSnapshot($this->replaceChecksum($component->render()->toString()));
    }

    public function testCreateNewPaymentSettings(): void
    {
        /** @var Registry $doctrine */
        $doctrine = self::getContainer()->get('doctrine');

        $paymentMethodRepository = $doctrine->getRepository(PaymentMethod::class);

        $component = $this->createLiveComponent(
            name: PaymentSettings::class,
            data: ['method' => 'lenco'],
            client: $this->client,
        )->actingAs($this->getUser());

        $paymentMethod = $paymentMethodRepository->findOneBy(['gatewayName' => 'lenco']);

        self::assertNull($paymentMethod);

        $component->set('payment_methods', [
            'name' => 'Lenco Test',
            'config' => [
                'api_token' => 'foo-bar-baz',
                'sandbox' => true,
            ],
            'enabled' => true,
        ])->call('save');

        $paymentMethod = $paymentMethodRepository->findOneBy(['gatewayName' => 'lenco-test']);
        self::assertInstanceOf(PaymentMethod::class, $paymentMethod);

        self::assertSame('Lenco Test', $paymentMethod->getName());
        self::assertSame('lenco', $paymentMethod->getFactoryName());
        self::assertSame('lenco-test', $paymentMethod->getGatewayName());
        self::assertTrue($paymentMethod->isEnabled());
        self::assertSame([
            'api_token' => 'foo-bar-baz',
            'public_key' => null,
            'sandbox' => true,
        ], $paymentMethod->getConfig());

        $this->assertMatchesHtmlSnapshot($this->replaceChecksum($component->render()->toString()));

        $component = $this->createLiveComponent(
            name: PaymentSettings::class,
            data: ['method' => 'lenco-test'],
            client: $this->client,
        )->actingAs($this->getUser());

        $this->assertMatchesHtmlSnapshot($this->replaceChecksum($component->render()->toString()));
    }

    public function testShowDeleteConfirmation(): void
    {
        $component = $this->createLiveComponent(
            name: PaymentSettings::class,
            data: ['method' => 'cash'],
            client: $this->client,
        )->actingAs($this->getUser());

        // Initially showDeleteConfirmation should be false
        $rendered = $component->render()->toString();
        self::assertStringNotContainsString('delete-confirmation-modal', $rendered);

        // Call showDeleteConfirmation action
        $component = $component->call('showDeleteConfirmation');

        // After calling showDeleteConfirmation, the modal should appear
        $rendered = $component->render()->toString();
        self::assertStringContainsString('delete-confirmation-modal', $rendered);
    }

    public function testCancelDelete(): void
    {
        $component = $this->createLiveComponent(
            name: PaymentSettings::class,
            data: ['method' => 'cash'],
            client: $this->client,
        )->actingAs($this->getUser());

        // First show the delete confirmation modal
        $component = $component->call('showDeleteConfirmation');

        $rendered = $component->render()->toString();
        self::assertStringContainsString('delete-confirmation-modal', $rendered);

        // Now cancel the delete
        $component = $component->call('cancelDelete');

        // After calling cancelDelete, modal should be hidden
        $rendered = $component->render()->toString();
        self::assertStringNotContainsString('delete-confirmation-modal', $rendered);
    }

    public function testPasswordPreservation(): void
    {
        $this->csrfTokenManager
            ->method('isTokenValid')
            ->willReturn(true);

        /** @var Registry $doctrine */
        $doctrine = self::getContainer()->get('doctrine');
        $paymentMethodRepository = $doctrine->getRepository(PaymentMethod::class);

        // Create a payment method with a password
        $component = $this->createLiveComponent(
            name: PaymentSettings::class,
            data: ['method' => 'lenco'],
            client: $this->client,
        )->actingAs($this->getUser());

        $component->set('payment_methods', [
            'name' => 'Lenco Test',
            'config' => [
                'api_token' => 'secret-password-123',
                'sandbox' => true,
            ],
            'enabled' => true,
        ])->call('save');

        $paymentMethod = $paymentMethodRepository->findOneBy(['gatewayName' => 'lenco-test']);
        self::assertInstanceOf(PaymentMethod::class, $paymentMethod);
        self::assertSame('secret-password-123', $paymentMethod->getConfig()['api_token']);

        // Update with a new password
        $component = $this->createLiveComponent(
            name: PaymentSettings::class,
            data: ['method' => 'lenco-test'],
            client: $this->client,
        )->actingAs($this->getUser());

        $component->set('payment_methods', [
            'name' => 'Lenco Updated',
            'config' => [
                'api_token' => 'new-password-456',
                'sandbox' => true, // Keep as true to avoid checkbox handling issues
            ],
            'enabled' => true,
        ])->call('save');

        $paymentMethod = $paymentMethodRepository->findOneBy(['gatewayName' => 'lenco-test']);
        self::assertInstanceOf(PaymentMethod::class, $paymentMethod);
        self::assertSame('Lenco Updated', $paymentMethod->getName());
        // Password should be updated to the new value
        self::assertSame('new-password-456', $paymentMethod->getConfig()['api_token']);
    }

    public function testModalClosesAfterSave(): void
    {
        $component = $this->createLiveComponent(
            name: PaymentSettings::class,
            data: ['method' => 'cash'],
            client: $this->client,
        )->actingAs($this->getUser());

        $component->set('payment_methods', [
            'name' => 'Cash Updated',
            'config' => [],
            'enabled' => true,
        ])->call('save');

        // Verify redirect doesn't include selectedGateway parameter
        $rendered = $component->render()->toString();
        self::assertStringContainsString('/payments/methods', $rendered);
        self::assertStringNotContainsString('selectedGateway', $rendered);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function paymentMethodsProvider(): iterable
    {
        self::bootKernel();
        $paymentFactories = self::getContainer()->get(PaymentFactories::class);

        foreach ($paymentFactories->getFactories() as $method => $factory) {
            yield $method => [$method];
        }
    }

    public function testTheSavedLencoTokenNeedNotBeTypedAgain(): void
    {
        /** @var Registry $doctrine */
        $doctrine = self::getContainer()->get('doctrine');
        $repository = $doctrine->getRepository(PaymentMethod::class);
        $save = function (array $config): void {
            $this->createLiveComponent(name: PaymentSettings::class, data: ['method' => 'lenco'], client: $this->client)
                ->actingAs($this->getUser())
                ->set('payment_methods', ['name' => 'Lenco', 'config' => $config, 'enabled' => true])
                ->call('save');
        };

        $save(['api_token' => 'saved-token']);
        $save(['api_token' => '', 'public_key' => 'pub-card-key']);
        $doctrine->getManager()->clear();
        self::assertSame(['api_token' => 'saved-token', 'public_key' => 'pub-card-key', 'sandbox' => false], $repository->findOneBy(['gatewayName' => 'lenco'])?->getConfig());

        // Emptying the public key switches cards off again.
        $save(['api_token' => '', 'public_key' => '']);
        $doctrine->getManager()->clear();
        self::assertSame(['api_token' => 'saved-token', 'public_key' => null, 'sandbox' => false], $repository->findOneBy(['gatewayName' => 'lenco'])?->getConfig());
    }
}
