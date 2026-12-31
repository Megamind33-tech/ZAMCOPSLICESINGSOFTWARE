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

namespace SolidInvoice\FinanceBundle\Message;

use Symfony\Component\Uid\Ulid;

/**
 * Send the service charges that are due. Queued in the transaction that records a payment, so that the
 * share goes out straight after it and the client never waits for it. The regular check is the backstop.
 */
final readonly class SendServiceCharges
{
    public function __construct(
        public Ulid $companyId,
    ) {
    }
}
