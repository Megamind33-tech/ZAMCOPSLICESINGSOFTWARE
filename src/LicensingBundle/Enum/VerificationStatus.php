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

namespace SolidInvoice\LicensingBundle\Enum;

/** What a member of the public is told about a document they check. */
enum VerificationStatus: string
{
    case Valid = 'valid';
    case NotYetValid = 'not_yet_valid';
    case Expired = 'expired';
    case Suspended = 'suspended';
    case Revoked = 'revoked';
    case Reversed = 'reversed';

    public function translationKey(): string
    {
        return 'document_verification.status.' . $this->value;
    }

    public function alertType(): string
    {
        return match ($this) {
            self::Valid => 'success',
            self::NotYetValid, self::Expired, self::Suspended => 'warning',
            self::Revoked, self::Reversed => 'danger',
        };
    }
}
