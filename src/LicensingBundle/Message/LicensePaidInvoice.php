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

namespace SolidInvoice\LicensingBundle\Message;

use Symfony\Component\Uid\Ulid;

/**
 * Give a fully paid invoice that has no licence its licence, when there is only one to give.
 */
final readonly class LicensePaidInvoice
{
    public function __construct(
        public Ulid $invoiceId,
        public Ulid $companyId,
    ) {
    }
}
