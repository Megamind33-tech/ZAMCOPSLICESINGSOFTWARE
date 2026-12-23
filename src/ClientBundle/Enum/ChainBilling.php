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

namespace SolidInvoice\ClientBundle\Enum;

/**
 * Who pays for the shops of a chain.
 */
enum ChainBilling: string
{
    /** The head office pays for all shops, on one invoice. */
    case Together = 'together';

    /** Every shop gets its own invoice and pays it itself. */
    case Separately = 'separately';
}
