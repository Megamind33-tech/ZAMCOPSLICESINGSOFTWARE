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

namespace SolidInvoice\LicensingBundle\Checklist;

use SolidInvoice\CoreBundle\Entity\CompanyUser;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\DashboardBundle\Checklist\ChecklistItemInterface;
use SolidInvoice\LicensingBundle\Service\StaffRoles;
use Symfony\Bundle\SecurityBundle\Security;
use function array_any;

final readonly class GiveOutRolesItem implements ChecklistItemInterface
{
    public function __construct(
        private StaffRoles $staffRoles,
        private Security $security,
    ) {
    }

    public function getName(): string
    {
        return 'dashboard.checklist.give_out_roles.name';
    }

    public function getDescription(): string
    {
        return 'dashboard.checklist.give_out_roles.description';
    }

    public function getIcon(): string
    {
        return 'tabler:users';
    }

    public function getRoute(): string
    {
        return '_licensing_staff';
    }

    public function getPriority(): int
    {
        return -50;
    }

    public function active(): bool
    {
        return $this->security->isGranted(StaffRole::Administrator->value);
    }

    public function isComplete(): bool
    {
        return array_any($this->staffRoles->members(), static fn (CompanyUser $member): bool => $member->hasStaffRole(StaffRole::Approver));
    }
}
