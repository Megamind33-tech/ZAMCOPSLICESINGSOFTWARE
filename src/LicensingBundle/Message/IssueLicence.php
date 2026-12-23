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
 * Issue the licence of an application, if nothing stands in the way any more. Queued when a payment is receipted,
 * an invoice is settled or an application is approved, in the same transaction. It is done afterwards, so that a
 * licence that cannot be made never undoes a payment that has arrived.
 */
final readonly class IssueLicence
{
    public function __construct(
        public Ulid $applicationId,
        public Ulid $companyId,
    ) {
    }
}
