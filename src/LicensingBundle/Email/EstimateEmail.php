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

namespace SolidInvoice\LicensingBundle\Email;

use SolidInvoice\CoreBundle\Contracts\ClientEmailInterface;
use SolidInvoice\LicensingBundle\Model\Estimate;
use SolidInvoice\MailerBundle\Email\MessageSubjectParametersInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;

/**
 * What a licence would cost, as a PDF.
 */
final class EstimateEmail extends TemplatedEmail implements ClientEmailInterface, MessageSubjectParametersInterface
{
    public function __construct(
        private readonly Estimate $estimate,
        string $pdf,
        string $fileName,
    ) {
        parent::__construct();

        $this->subject('estimate.subject');
        $this->htmlTemplate('@SolidInvoiceLicensing/Email/estimate.html.twig');
        $this->textTemplate('@SolidInvoiceLicensing/Email/estimate.txt.twig');
        $this->context(['estimate' => $estimate]);
        $this->attach($pdf, $fileName, 'application/pdf');
    }

    public function getMessageSubjectParameters(): array
    {
        return ['%number%' => $this->estimate->application->getNumber()];
    }
}
