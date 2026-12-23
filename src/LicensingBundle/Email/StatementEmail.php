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
use SolidInvoice\LicensingBundle\Model\Statement;
use SolidInvoice\LicensingBundle\Report\ClientAccount;
use SolidInvoice\MailerBundle\Email\MessageSubjectParametersInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;

/**
 * A client's statement, as a PDF.
 *
 * @phpstan-import-type Account from ClientAccount
 */
final class StatementEmail extends TemplatedEmail implements ClientEmailInterface, MessageSubjectParametersInterface
{
    /**
     * @param array<string, Account> $accounts
     */
    public function __construct(
        private readonly Statement $statement,
        array $accounts,
        string $pdf,
        string $fileName,
    ) {
        parent::__construct();

        $this->subject('statement.subject');
        $this->htmlTemplate('@SolidInvoiceLicensing/Email/statement.html.twig');
        $this->textTemplate('@SolidInvoiceLicensing/Email/statement.txt.twig');
        $this->context(['statement' => $statement, 'accounts' => $accounts]);
        $this->attach($pdf, $fileName, 'application/pdf');
    }

    public function getMessageSubjectParameters(): array
    {
        return ['%from%' => $this->statement->from->format('d M Y'), '%until%' => $this->statement->until->format('d M Y')];
    }
}
