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

namespace SolidInvoice\FinanceBundle;

use Symfony\Component\HttpKernel\Bundle\Bundle;

/**
 * ZAMCOPS financial core: payment verification, allocations, receipts, reversals and an
 * append-only audit trail, layered on top of the upstream payment and invoice bundles.
 */
final class SolidInvoiceFinanceBundle extends Bundle
{
    public const NAMESPACE = __NAMESPACE__;
}
