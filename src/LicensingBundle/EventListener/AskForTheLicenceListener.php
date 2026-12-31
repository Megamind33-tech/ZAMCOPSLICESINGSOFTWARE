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

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * An invoice without a licence type never brings a licence, so "Create invoice" asks for it first. Its page links
 * back to the free-text invoice for charges that are not for a licence.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\DirectInvoiceTest
 */
final readonly class AskForTheLicenceListener
{
    public function __construct(
        #[Autowire(env: 'bool:SOLIDINVOICE_SINGLE_OFFICE')]
        private bool $singleOffice,
        private UrlGeneratorInterface $router,
    ) {
    }

    /** After the firewall, so that somebody who is not signed in is sent to sign in first. */
    #[AsEventListener(priority: -10)]
    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if (! $this->singleOffice || '_invoices_create' !== $request->attributes->get('_route') || ! $request->isMethod('GET') || $request->query->has('other')) {
            return;
        }

        $client = $request->attributes->get('client');
        $event->setResponse(new RedirectResponse($this->router->generate('_licensing_invoice_new', is_string($client) && '' !== $client ? ['client' => $client] : [])));
    }
}
