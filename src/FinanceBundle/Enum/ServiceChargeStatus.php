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

namespace SolidInvoice\FinanceBundle\Enum;

enum ServiceChargeStatus: string
{
    /** Still to be sent. */
    case Due = 'due';

    /** Lenco was asked to send it and has not yet said that it arrived. */
    case Sending = 'sending';

    case Sent = 'sent';
}
