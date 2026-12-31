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

namespace SolidInvoice\LicensingBundle\Menu;

use Knp\Menu\ItemInterface;
use SolidInvoice\CoreBundle\Enum\Menu\MenuPriority;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\CoreBundle\Security\BillingVoter;
use SolidInvoice\CoreBundle\Security\IncomeVoter;
use SolidWorx\Platform\PlatformBundle\Attributes\Menu\MenuBuilder;

final class LicensingMenu
{
    #[MenuBuilder(name: 'sidebar', priority: MenuPriority::PRIORITY_LICENSING->value)]
    public function sidebar(ItemInterface $menu): void
    {
        $section = $menu->addChild('licence.menu.main', ['extras' => ['icon' => 'shield-check']]);

        $section->addChild('licence.menu.direct_invoice', ['route' => '_licensing_invoice_new', 'extras' => ['icon' => 'file-invoice', 'role' => BillingVoter::MANAGE]]);
        $section->addChild('licence.menu.applications', ['route' => '_licensing_applications', 'extras' => ['icon' => 'file-text']]);
        $section->addChild('licence.menu.licences', ['route' => '_licensing_licences', 'extras' => ['icon' => 'shield-check']]);
        $section->addChild('licence.menu.chains', ['route' => '_licensing_chains', 'extras' => ['icon' => 'building-store']]);
        $section->addChild('licence.menu.payments', ['route' => '_licensing_payments', 'extras' => ['icon' => 'cash']]);
        $section->addChild('licence.menu.reversals', ['route' => '_licensing_reversals', 'extras' => ['icon' => 'arrow-back-up']]);
        $section->addChild('licence.menu.officers', ['route' => '_licensing_officers', 'extras' => ['icon' => 'address-book']]);
        $section->addChild('licence.menu.income', ['route' => '_licensing_income', 'extras' => ['icon' => 'chart-bar', 'role' => IncomeVoter::VIEW]]);
        $section->addChild('licence.menu.documents', ['route' => '_licensing_documents', 'extras' => ['icon' => 'file-type-pdf']]);
        $section->addChild('licence.menu.types', ['route' => '_licensing_types', 'extras' => ['icon' => 'settings']]);
        $section->addChild('licence.menu.templates', ['route' => '_licensing_templates', 'extras' => ['icon' => 'palette', 'role' => StaffRole::Administrator->value]]);
        $section->addChild('licence.menu.staff', ['route' => '_licensing_staff', 'extras' => ['icon' => 'users', 'role' => StaffRole::Administrator->value]]);
    }
}
