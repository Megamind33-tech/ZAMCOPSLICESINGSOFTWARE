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
 * Confirm a payment that was recorded by hand with its proof and is still waiting.
 */
final readonly class ConfirmProvenPayment
{
    public function __construct(
        public Ulid $paymentId,
        public Ulid $companyId,
    ) {
    }
}
