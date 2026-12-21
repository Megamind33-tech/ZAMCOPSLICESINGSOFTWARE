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

namespace SolidInvoice\LicensingBundle;

use Symfony\Component\HttpKernel\Bundle\Bundle;

/**
 * ZAMCOPS licensing workflow: application, assessment, fee, invoice, approval, issuance, renewal.
 * Approval is deliberately independent of payment.
 */
final class SolidInvoiceLicensingBundle extends Bundle
{
    public const NAMESPACE = __NAMESPACE__;
}
