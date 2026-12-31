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

use SolidInvoice\CoreBundle\Entity\CustomField\CustomField;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\PaymentBundle\Entity\PaymentMethod;
use SolidInvoice\TaxBundle\Entity\Tax;
use SolidInvoice\TaxBundle\Entity\TaxIdentifier;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use function in_array;

/**
 * Closes the pages, live forms and REST writes that set the office up, or let other software in,
 * to everybody but an administrator. Kept in one place, as those come from many bundles. The settings, payment
 * method and design pages say so on their own classes.
 *
 * @see \SolidInvoice\UserBundle\Tests\Functional\AdminAccessTest
 */
final readonly class AdminAccessListener
{
    private const array ROUTES = [
        '_users_list',
        '_user_invite',
        '_user_resend_invite',
        '_user_delete_invite',
        '_tax_rates',
        '_tax_rates_add',
        '_tax_rates_edit',
        '_settings_custom_fields',
        '_settings_custom_fields_create',
        '_settings_custom_fields_edit',
        '_settings_custom_fields_delete',
        '_settings_custom_fields_reorder',
        '_notification_integration',
        '_delete_company',
        'custom_field_reorder',
        // Both let other software into the system: an API key, and connecting an AI tool.
        '_api_keys_index',
        'mcp_oauth_authorize',
    ];

    private const array COMPONENTS = [
        'ApiTokenHistoryModal',
        'ApiTokenList',
        'ApiTokenStats',
        'ApiTokens',
        'CreateApiToken',
        'CompanyTaxIdentifiers',
        'CustomFieldForm',
        'NotificationIntegrations',
        'NotificationMarketplace',
        'NotificationTransportConfiguration',
        'PaymentMarketplace',
    ];

    private const array RESOURCES = [CustomField::class, PaymentMethod::class, Tax::class, TaxIdentifier::class];

    public function __construct(
        private Security $security,
    ) {
    }

    #[AsEventListener]
    public function __invoke(ControllerArgumentsEvent $event): void
    {
        // Signing in comes first: the firewall sends a visitor to the login page.
        if ($this->setsUpTheOffice($event->getRequest()) && ! $this->security->isGranted(StaffRole::Administrator->value)) {
            throw new AccessDeniedException('Only an administrator can set up the office or let other software in.');
        }
    }

    private function setsUpTheOffice(Request $request): bool
    {
        if (in_array($request->attributes->get('_route'), self::ROUTES, true)
            || in_array($request->attributes->get('_live_component'), self::COMPONENTS, true)) {
            return true;
        }

        return ! $request->isMethodSafe() && in_array($request->attributes->get('_api_resource_class'), self::RESOURCES, true);
    }
}
