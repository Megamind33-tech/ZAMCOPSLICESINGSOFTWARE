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

namespace SolidInvoice\CoreBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidWorx\Platform\PlatformBundle\Model\UserTenant;
use function array_column;
use function array_filter;
use function array_values;

/**
 * A user's membership of a company: the platform's tenant membership, kept in `user_company`.
 */
#[ORM\Entity]
#[ORM\Table(name: self::TABLE_NAME)]
#[ORM\UniqueConstraint(name: 'uniq_user_company', columns: ['user_id', 'company_id'])]
#[ORM\AssociationOverrides([
    new ORM\AssociationOverride(name: 'user', inversedBy: 'memberships'),
    new ORM\AssociationOverride(
        name: 'tenant',
        joinColumns: [new ORM\JoinColumn(name: 'company_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')],
        inversedBy: 'memberships',
    ),
])]
class CompanyUser extends UserTenant
{
    final public const string TABLE_NAME = 'user_company';

    /**
     * Null means none. A member starts with no staff role, except the first of a company.
     *
     * @var list<string>|null
     */
    #[ORM\Column(name: 'staff_roles', type: Types::JSON, nullable: true)]
    private ?array $staffRoles = null;

    /**
     * @return list<StaffRole>
     */
    public function getStaffRoles(): array
    {
        return array_values(array_filter(StaffRole::cases(), $this->hasStaffRole(...)));
    }

    public function hasStaffRole(StaffRole $role): bool
    {
        return \in_array($role->value, $this->staffRoles ?? [], true);
    }

    /**
     * @param list<StaffRole> $roles
     */
    public function setStaffRoles(array $roles): void
    {
        $this->staffRoles = [] === $roles ? null : array_column($roles, 'value');
    }
}
