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

namespace SolidInvoice\LicensingBundle\Action\Concerns;

use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Service\ClientMail;
use Symfony\Contracts\Service\Attribute\Required;

trait BillsApplications
{
    private ClientMail $clientMail;

    #[Required]
    public function setClientMail(
        ClientMail $clientMail
    ): void {
        $this->clientMail = $clientMail;
    }

    /** Tells the officer whether the invoice reaches the client by itself. */
    private function sayWhereTheInvoiceWent(LicenceApplication $application): bool
    {
        $invoice = $application->getInvoice();

        $this->addFlash('success', match (true) {
            ! $invoice instanceof Invoice => 'licence.flash.billed_chain',
            $this->clientMail->canEmail($invoice) => 'licence.flash.billed',
            default => 'licence.flash.billed_no_email',
        });

        return true;
    }
}
