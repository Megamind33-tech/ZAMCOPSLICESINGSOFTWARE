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

namespace SolidInvoice\CoreBundle\Feature;

use SolidInvoice\SaasBundle\Feature\Feature;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use function is_string;
use function preg_match;

/**
 * The pages, live forms and REST endpoints of a feature the office does not use are not there.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\UnusedFeaturesTest
 */
final readonly class UnusedFeatureListener
{
    // Matched against the route name and, for the API, the path.
    private const array PATTERNS = [
        [Feature::Products, '#^_products|^/api/(?:clients/[^/]+/)?products\b#'],
        [Feature::Quotes, '#^_quotes_|^_(?:send|transition)_quote$|^_view_quote_external$|^/api/(?:clients/[^/]+/)?quotes\b#'],
        [Feature::RecurringInvoices, '#^_invoices_\w*recurring$|^_action_recurring_invoice$|^/api/(?:clients/[^/]+/)?recurring-invoices\b#'],
    ];

    private const array COMPONENTS = [
        'CreateQuote' => Feature::Quotes,
        'CreateRecurringInvoice' => Feature::RecurringInvoices,
    ];

    public function __construct(
        private OfficeFeatures $officeFeatures,
    ) {
    }

    // After the router (32), before the firewall (8)
    #[AsEventListener(priority: 16)]
    public function __invoke(RequestEvent $event): void
    {
        // The error page is a sub-request for the same address.
        if (! $event->isMainRequest()) {
            return;
        }

        $feature = $this->feature($event->getRequest());

        if ($feature instanceof Feature && ! $this->officeFeatures->uses($feature)) {
            throw new NotFoundHttpException('This office does not use this feature.');
        }
    }

    private function feature(Request $request): ?Feature
    {
        $route = $request->attributes->get('_route');
        $component = $request->attributes->get('_live_component');

        if (is_string($component) && isset(self::COMPONENTS[$component])) {
            return self::COMPONENTS[$component];
        }

        foreach (self::PATTERNS as [$feature, $pattern]) {
            if ((is_string($route) && 1 === preg_match($pattern, $route)) || 1 === preg_match($pattern, $request->getPathInfo())) {
                return $feature;
            }
        }

        return null;
    }
}
