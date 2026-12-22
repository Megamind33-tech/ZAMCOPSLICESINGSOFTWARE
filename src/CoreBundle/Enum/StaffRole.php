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

namespace SolidInvoice\CoreBundle\Enum;

use SolidInvoice\CoreBundle\Security\StaffRoleVoter;

/**
 * What a member of staff may do in one company. Kept on the membership, so it ends with it.
 * The names are security attributes: `is_granted('STAFF_ISSUER')`.
 *
 * @see StaffRoleVoter
 */
enum StaffRole: string
{
    /** Gives out roles. Grants none of the powers below by itself. */
    case Administrator = 'STAFF_ADMINISTRATOR';

    /** Sees the income report. Changes nothing. */
    case GeneralManager = 'STAFF_GENERAL_MANAGER';

    /** Adds tariffs and sets their fees and the price index. Nobody else can. */
    case ChiefLicensingOfficer = 'STAFF_CHIEF_LICENSING_OFFICER';

    /** Checks applications and recommends for or against. */
    case Assessor = 'STAFF_ASSESSOR';

    /** Approves or rejects assessed applications, approves payment reversals, and revokes licences. */
    case Approver = 'STAFF_APPROVER';

    /** Issues licences for approved applications. */
    case Issuer = 'STAFF_ISSUER';

    /** Raises and changes invoices, records and confirms payments, and asks for reversals. */
    case Finance = 'STAFF_FINANCE';

    public function key(): string
    {
        return strtolower(substr($this->value, 6));
    }
}
