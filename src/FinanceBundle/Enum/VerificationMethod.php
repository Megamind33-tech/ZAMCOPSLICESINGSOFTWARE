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

enum VerificationMethod: string
{
    /** The payment gateway confirmed the payment server to server. */
    case GatewayConfirmed = 'gateway_confirmed';

    /** Matched to a line on a bank statement. */
    case BankStatement = 'bank_statement';

    /** A finance officer inspected supporting evidence (deposit slip, mobile money message). */
    case ManualEvidence = 'manual_evidence';
}
