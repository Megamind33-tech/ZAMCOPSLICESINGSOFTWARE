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

namespace SolidInvoice\LicensingBundle\EventListener;

use SolidInvoice\LicensingBundle\Service\OfficeCreator;
use SolidInvoice\UserBundle\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The office is made during the installation. Should it be missing, the first user to sign in gets it
 * made for them instead of being asked to set one up. Runs before the platform's scope guard, which
 * would send them to its company creation page.
 */
#[AsEventListener(event: KernelEvents::CONTROLLER, priority: 10)]
final readonly class OpenOffice
{
    public function __construct(
        private Security $security,
        private OfficeCreator $officeCreator,
    ) {
    }

    public function __invoke(ControllerEvent $event): void
    {
        $user = $this->security->getUser();

        if (! $event->isMainRequest() || ! $user instanceof User || ! $user->getCompanies()->isEmpty() || ! $this->security->isGranted('IS_AUTHENTICATED_FULLY')) {
            return;
        }

        if ($this->officeCreator->createFor($user)) {
            $event->setController(static fn (): RedirectResponse => new RedirectResponse('/'));
        }
    }
}
