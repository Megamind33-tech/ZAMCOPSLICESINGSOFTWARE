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

namespace SolidInvoice\CoreBundle\Listener;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use function preg_match;

/**
 * Answers "not found" for the parts of the application that are switched off: access for AI
 * assistants (MCP and the OAuth server that signs them in), and the installer's screen once the
 * application is installed. It runs after routing and before the firewalls.
 *
 * @see \SolidInvoice\CoreBundle\Tests\Listener\DisabledFeaturesListenerTest
 */
final readonly class DisabledFeaturesListener
{
    /**
     * "/oauth/connect" is not listed: that is signing in with Google, not an AI assistant.
     */
    private const string AI_ACCESS_PATHS = '#^/(?:_mcp(?:/|$)|oauth/(?:authorize|token|register|revoke)/?$|\.well-known/(?:oauth-authorization-server|oauth-protected-resource|mcp/|agent-skills/|ai-catalog\.json)|auth\.md$|profile/connected-apps(?:/|$))#';

    public function __construct(
        #[Autowire(env: 'bool:SOLIDINVOICE_ENABLE_AI_ACCESS')]
        private bool $aiAccess,
        #[Autowire(env: 'SOLIDINVOICE_INSTALLED')]
        private ?string $installed,
    ) {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 20)]
    public function onKernelRequest(RequestEvent $event): void
    {
        // The "not found" page is drawn by a sub-request with the same path, which has to get through
        if (! $event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();

        if (! $this->aiAccess && 1 === preg_match(self::AI_ACCESS_PATHS, $request->getPathInfo())) {
            throw new NotFoundHttpException();
        }

        if ((string) $this->installed !== '' && $request->attributes->get('_live_component') === 'SystemInstallation') {
            throw new NotFoundHttpException();
        }
    }
}
