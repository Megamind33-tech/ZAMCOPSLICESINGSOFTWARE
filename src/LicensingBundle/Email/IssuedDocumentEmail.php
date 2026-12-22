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
use SolidInvoice\LicensingBundle\Entity\IssuedDocument;
use SolidInvoice\MailerBundle\Email\MessageSubjectParametersInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;

/**
 * An official receipt or licence, with the PDF exactly as it was issued.
 */
final class IssuedDocumentEmail extends TemplatedEmail implements ClientEmailInterface, MessageSubjectParametersInterface
{
    public function __construct(
        private readonly IssuedDocument $document,
        string $pdf,
    ) {
        parent::__construct();

        $this->subject('issued_document.subject.' . $document->getKind()->value);
        $this->htmlTemplate('@SolidInvoiceLicensing/Email/issued_document.html.twig');
        $this->textTemplate('@SolidInvoiceLicensing/Email/issued_document.txt.twig');
        $this->context(['document' => $document]);
        $this->attach($pdf, $document->getNumber() . '.pdf', 'application/pdf');
    }

    public function getMessageSubjectParameters(): array
    {
        return ['%number%' => $this->document->getNumber()];
    }
}
