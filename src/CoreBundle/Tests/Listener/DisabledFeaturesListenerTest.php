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

namespace SolidInvoice\CoreBundle\Tests\Listener;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SolidInvoice\CoreBundle\Listener\DisabledFeaturesListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class DisabledFeaturesListenerTest extends TestCase
{
    #[DataProvider('aiAccessPaths')]
    public function testAiAccessIsNotFoundWhenOff(string $path): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->handle(new DisabledFeaturesListener(false, '2026-01-01'), Request::create($path));
    }

    /**
     * @return iterable<array{string}>
     */
    public static function aiAccessPaths(): iterable
    {
        yield ['/_mcp'];
        yield ['/oauth/authorize'];
        yield ['/oauth/token'];
        yield ['/oauth/register'];
        yield ['/oauth/revoke'];
        yield ['/.well-known/oauth-authorization-server'];
        yield ['/.well-known/oauth-protected-resource/_mcp'];
        yield ['/.well-known/mcp/server-card.json'];
        yield ['/.well-known/agent-skills/index.json'];
        yield ['/.well-known/ai-catalog.json'];
        yield ['/auth.md'];
        yield ['/profile/connected-apps'];
    }

    #[DataProvider('otherPaths')]
    public function testEverythingElseIsLeftAlone(string $path): void
    {
        $this->handle(new DisabledFeaturesListener(false, '2026-01-01'), Request::create($path));

        $this->addToAssertionCount(1);
    }

    /**
     * @return iterable<array{string}>
     */
    public static function otherPaths(): iterable
    {
        yield ['/'];
        yield ['/oauth/connect/google'];
        yield ['/payments/create/abc'];
        yield ['/lenco/webhook'];
    }

    public function testTheInstallerScreenClosesOnceInstalled(): void
    {
        $request = Request::create('/_components/SystemInstallation');
        $request->attributes->set('_live_component', 'SystemInstallation');

        $this->handle(new DisabledFeaturesListener(true, null), $request);

        $this->expectException(NotFoundHttpException::class);

        $this->handle(new DisabledFeaturesListener(true, '2026-01-01'), $request);
    }

    private function handle(DisabledFeaturesListener $listener, Request $request): void
    {
        $listener->onKernelRequest(new RequestEvent(self::createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));
    }
}
