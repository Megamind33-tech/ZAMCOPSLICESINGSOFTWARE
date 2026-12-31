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

namespace SolidInvoice\CoreBundle\Security;

use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Entity\Line;
use SolidInvoice\InvoiceBundle\Entity\RecurringInvoice;
use SolidInvoice\InvoiceBundle\Entity\RecurringInvoiceLine;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\UserBundle\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use function array_any;
use function in_array;
use function is_string;
use function preg_match;

/**
 * Every member of staff raises invoices: that is the officers' job. What changes one afterwards, and what
 * touches money, is for Finance.
 *
 * Closes the pages, live forms and REST endpoints that change invoices and payments to staff
 * without {@see BillingVoter::MANAGE}. Kept in one place, as those come from many bundles.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\BillingAccessTest
 */
final readonly class BillingAccessListener
{
    private const array ROUTES = [
        '_invoices_create_recurring',
        '_invoices_edit',
        '_invoices_edit_recurring',
        '_invoices_clone',
        '_invoices_clone_recurring',
        '_action_invoice',
        '_action_recurring_invoice',
        '_clients_delete',
    ];

    private const array COMPONENTS = ['CreateRecurringInvoice'];

    public const array RESOURCES = [Invoice::class, Line::class, RecurringInvoice::class, RecurringInvoiceLine::class, Payment::class];

    public function __construct(
        private Security $security,
    ) {
    }

    #[AsEventListener]
    public function __invoke(ControllerArgumentsEvent $event): void
    {
        if ($this->changesBilling($event->getRequest(), $event->getArguments()) && ! $this->security->isGranted(BillingVoter::MANAGE)) {
            throw new AccessDeniedException('Only staff with the Finance role can change invoices and payments.');
        }
    }

    /**
     * @param array<int, mixed> $arguments
     */
    private function changesBilling(Request $request, array $arguments): bool
    {
        $route = $request->attributes->get('_route');

        if (in_array($route, self::ROUTES, true) || in_array($request->attributes->get('_live_component'), self::COMPONENTS, true)) {
            return true;
        }

        // Clients pay on the same page without signing in. Staff record payments on it.
        if ('_payments_create' === $route) {
            return $this->security->getUser() instanceof User;
        }

        // Accepting a quote raises an invoice.
        if ('_transition_quote' === $route) {
            return 'accept' === $request->attributes->get('action');
        }

        // Sending an invoice again is fine, but sending a draft also raises it.
        if ('_send_invoice' === $route) {
            return array_any($arguments, static fn (mixed $argument): bool => $argument instanceof Invoice && InvoiceStatus::Draft === $argument->getStatus());
        }

        $resource = $request->attributes->get('_api_resource_class');

        return is_string($resource)
            && ! $request->isMethodSafe()
            && (in_array($resource, self::RESOURCES, true) || (Client::class === $resource && $request->isMethod(Request::METHOD_DELETE)) || $this->raisesInvoice($request));
    }

    private function raisesInvoice(Request $request): bool
    {
        return 1 === preg_match('#/quotes/[^/]+/(?:invoice|transitions/accept)$#', $request->getPathInfo());
    }
}
