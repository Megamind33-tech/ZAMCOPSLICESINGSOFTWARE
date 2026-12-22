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

namespace SolidInvoice\LicensingBundle\Service;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SolidInvoice\FinanceBundle\Entity\Receipt;
use SolidInvoice\FinanceBundle\Enum\ReceiptType;
use SolidInvoice\FinanceBundle\Event\ReceiptIssued;
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\FinanceBundle\Service\AuditTrail;
use SolidInvoice\FinanceBundle\Service\FinanceTransaction;
use SolidInvoice\LicensingBundle\Entity\IssuedDocument;
use SolidInvoice\LicensingBundle\Entity\Licence;
use SolidInvoice\LicensingBundle\Enum\DocumentKind;
use SolidInvoice\PaymentBundle\Config\ConfigProvider;
use SolidInvoice\SettingsBundle\SystemConfig;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use function array_flip;
use function array_intersect_key;
use function bin2hex;
use function hash;
use function random_bytes;

/**
 * Produces and files the PDF of a licence or receipt at the moment it is issued. It runs in the
 * issuing transaction: if the document cannot be produced, nothing is issued.
 */
final readonly class DocumentIssuer
{
    /** What the public verification page may show; contact details and payment references stay private. */
    private const array PUBLIC_FACTS = ['client', 'licence_type', 'units', 'unit_label', 'valid_from', 'valid_until', 'amount', 'date'];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private FinanceTransaction $transaction,
        private DocumentTemplates $templates,
        private DocumentValues $values,
        private DocumentRenderer $renderer,
        private DocumentPdf $pdf,
        private DocumentStorage $storage,
        private AuditTrail $audit,
        private ClientMail $clientMail,
        private SystemConfig $config,
        private ClockInterface $clock,
    ) {
    }

    #[AsEventListener]
    public function onReceiptIssued(ReceiptIssued $event): void
    {
        $code = bin2hex(random_bytes(16));

        $document = $this->issue(
            ReceiptType::Full === $event->receipt->getType() ? DocumentKind::Receipt : DocumentKind::PartialReceipt,
            $event->receipt,
            $code,
            $this->values->forReceipt($event->receipt, $code),
            $event->issuer,
        );

        if ('1' === $this->config->get(ConfigProvider::RECEIPT_AUTO_SEND)) {
            $this->clientMail->queue($document);
        }
    }

    public function issueLicence(Licence $licence, Actor $issuer): IssuedDocument
    {
        $document = $this->issue(DocumentKind::Licence, $licence, $licence->getVerificationCode(), $this->values->forLicence($licence), $issuer);
        $this->clientMail->queue($document);

        return $document;
    }

    /**
     * @param array<string, string> $values
     */
    private function issue(DocumentKind $kind, Licence | Receipt $subject, string $code, array $values, Actor $issuer): IssuedDocument
    {
        return $this->transaction->run(function () use ($kind, $subject, $code, $values, $issuer): IssuedDocument {
            $template = $this->templates->current($kind);
            $pdf = $this->pdf->generate($this->renderer->render($template, $values));
            $now = DateTimeImmutable::createFromInterface($this->clock->now());

            $document = new IssuedDocument(
                $kind,
                $subject->getNumber(),
                $code,
                $subject,
                $template->getVersion(),
                array_intersect_key($values, array_flip(self::PUBLIC_FACTS)),
                $this->storage->store($subject->getCompany()->getId() . '/' . $now->format('Y'), $pdf),
                hash('sha256', $pdf),
                $now,
            );

            $this->entityManager->persist($document);
            $this->entityManager->flush();

            $this->audit->record('document.issued', 'IssuedDocument', $subject->getNumber(), $issuer, [
                'kind' => $kind->value,
                'template_version' => $template->getVersion(),
                'sha256' => $document->getSha256(),
            ]);

            return $document;
        });
    }
}
