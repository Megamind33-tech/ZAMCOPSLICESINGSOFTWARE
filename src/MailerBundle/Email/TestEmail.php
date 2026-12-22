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

namespace SolidInvoice\MailerBundle\Email;

use Symfony\Bridge\Twig\Mime\TemplatedEmail;

/**
 * Sent to whoever asks for it, to see whether the mail account works.
 */
final class TestEmail extends TemplatedEmail
{
    public function __construct(string $to)
    {
        parent::__construct();

        $this->to($to);
        $this->subject('test_email.subject');
        $this->htmlTemplate('@SolidInvoiceMailer/Email/test.html.twig');
        $this->textTemplate('@SolidInvoiceMailer/Email/test.txt.twig');
    }
}
