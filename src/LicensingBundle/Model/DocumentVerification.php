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

namespace SolidInvoice\LicensingBundle\Model;

use SolidInvoice\LicensingBundle\Enum\DocumentKind;
use SolidInvoice\LicensingBundle\Enum\VerificationStatus;

final readonly class DocumentVerification
{
    /**
     * @param array<string, string> $facts
     */
    public function __construct(
        public DocumentKind $kind,
        public string $number,
        public array $facts,
        public VerificationStatus $status,
    ) {
    }
}
