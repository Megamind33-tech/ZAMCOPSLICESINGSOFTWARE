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

namespace SolidInvoice\InvoiceBundle\Manager;

use Carbon\CarbonImmutable;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Mpdf\MpdfException;
use SolidInvoice\ClientBundle\Repository\ClientRepository;
use SolidInvoice\CoreBundle\Pdf\Generator;
use SolidInvoice\InvoiceBundle\Email\PaymentReceiptEmail;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\PaymentBundle\Entity\Payment;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Twig\Environment;
use Twig\Error\LoaderError;
use Twig\Error\RuntimeError;
use Twig\Error\SyntaxError;

/**
 * Receipts are rendered from the payment on demand, never stored.
 *
 * @see \SolidInvoice\InvoiceBundle\Tests\Functional\PaymentReceiptTest
 */
final readonly class ReceiptManager
{
    public function __construct(
        private Generator $generator,
        private Environment $twig,
        private MailerInterface $mailer,
        private ClientRepository $clientRepository,
        private EntityManagerInterface $entityManager,
        private OfficialReceiptsInterface $official,
    ) {
    }

    public function canPrintPdf(): bool
    {
        return $this->generator->canPrintPdf();
    }

    /** Whether receipts are issued officially, so that this class makes none itself. */
    public function isOfficial(): bool
    {
        return $this->official->areUsed();
    }

    /** The number of the official receipt, or null when there is none (yet). */
    public function officialNumber(Payment $payment): ?string
    {
        return $this->official->number($payment);
    }

    /**
     * @throws MpdfException|LoaderError|RuntimeError|SyntaxError
     */
    public function pdf(Payment $payment): string
    {
        if ($this->official->areUsed()) {
            return $this->official->pdf($payment) ?? throw new LogicException('This payment has no receipt yet.');
        }

        return $this->generator->generate($this->html($payment));
    }

    /**
     * The markup the PDF is made from.
     *
     * @throws LoaderError|RuntimeError|SyntaxError
     */
    public function html(Payment $payment): string
    {
        $this->clientRepository->initializeArchived($payment->getClient());

        return $this->twig->render('@SolidInvoiceInvoice/Pdf/receipt.html.twig', ['payment' => $payment, 'invoice' => $payment->getInvoice()]);
    }

    public static function filename(Payment $payment): string
    {
        return sprintf('receipt_%s.pdf', $payment->getReceiptNumber());
    }

    /**
     * Emails the receipt, with the PDF attached, to the invoice's contacts. False when there is no
     * receipt to send or nobody to send it to.
     *
     * @throws TransportExceptionInterface|MpdfException|LoaderError|RuntimeError|SyntaxError
     */
    public function send(Payment $payment): bool
    {
        if ($this->official->areUsed()) {
            return $this->official->send($payment);
        }

        $invoice = $payment->getInvoice();

        if (! $payment->hasReceipt() || ! $invoice instanceof Invoice || $invoice->getUsers()->isEmpty()) {
            return false;
        }

        $email = new PaymentReceiptEmail($payment);

        if ($this->canPrintPdf()) {
            $email->attach($this->pdf($payment), self::filename($payment), 'application/pdf');
        }

        $this->mailer->send($email);

        $payment->setReceiptSentAt(CarbonImmutable::now());
        $this->entityManager->flush();

        return true;
    }
}
