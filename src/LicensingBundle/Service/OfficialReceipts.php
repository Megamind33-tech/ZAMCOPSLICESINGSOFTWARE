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

use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\FinanceBundle\Entity\Receipt;
use SolidInvoice\InvoiceBundle\Manager\OfficialReceiptsInterface;
use SolidInvoice\LicensingBundle\Entity\IssuedDocument;
use SolidInvoice\PaymentBundle\Entity\Payment;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * In this office the only receipt is the numbered one that follows a confirmed payment.
 */
#[AsAlias]
final readonly class OfficialReceipts implements OfficialReceiptsInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private DocumentStorage $storage,
        private ClientMail $clientMail,
        #[Autowire(env: 'bool:SOLIDINVOICE_SINGLE_OFFICE')]
        private bool $singleOffice,
    ) {
    }

    public function areUsed(): bool
    {
        return $this->singleOffice;
    }

    public function pdf(Payment $payment): ?string
    {
        $document = $this->latest($payment);

        return $document instanceof IssuedDocument ? $this->storage->read($document) : null;
    }

    public function number(Payment $payment): ?string
    {
        return $this->latest($payment)?->getNumber();
    }

    public function send(Payment $payment): bool
    {
        $document = $this->latest($payment);

        if (! $document instanceof IssuedDocument) {
            return false;
        }

        $this->clientMail->queue($document);

        return true;
    }

    private function latest(Payment $payment): ?IssuedDocument
    {
        $receipts = $this->entityManager->getRepository(Receipt::class)->findBy(['payment' => $payment]);

        return [] === $receipts ? null : $this->entityManager->getRepository(IssuedDocument::class)->findOneBy(['receipt' => $receipts], ['issuedAt' => 'DESC']);
    }
}
