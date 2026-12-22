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

namespace SolidInvoice\UserBundle\Security;

use SolidWorx\Platform\PlatformBundle\Controller\Security\TwoFactorConfiguration;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use function in_array;

/**
 * Sends staff who must use the second step, and have not set it up, to the page where they do.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\SecondStepTest
 */
final readonly class SecondStepListener
{
    private const string SETUP = '_2fa_list';

    private const array OPEN = [self::SETUP, '_logout', '_logout_main'];

    private const string SETUP_COMPONENT = 'User:TwoFactorSettings';

    // The platform's own version of the setup page, which also offers codes by email.
    private const string PLATFORM_COMPONENT = 'Platform:Security:TwoFactor';

    public function __construct(
        private SecondStep $secondStep,
        private Security $security,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    #[AsEventListener]
    public function __invoke(ControllerEvent $event): void
    {
        $request = $event->getRequest();

        if (! $event->isMainRequest() || 'main' !== $this->security->getFirewallConfig($request)?->getName()) {
            return;
        }

        $route = $request->attributes->get('_route');
        $component = $request->attributes->get('_live_component');

        if (! $this->secondStep->offersEmail() && self::PLATFORM_COMPONENT === $component) {
            throw new NotFoundHttpException('The second step is set up on another page.');
        }

        $duplicate = ! $this->secondStep->offersEmail() && TwoFactorConfiguration::ROUTE_NAME === $route;

        if ($duplicate || (! in_array($route, self::OPEN, true) && self::SETUP_COMPONENT !== $component && $this->secondStep->isMissing())) {
            $event->setController(fn (): RedirectResponse => new RedirectResponse($this->urlGenerator->generate(self::SETUP)));
        }
    }
}
