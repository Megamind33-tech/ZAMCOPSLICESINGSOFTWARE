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
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Repository\ClientRepository;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\LicensingBundle\Entity\IssuedDocument;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Enum\ApplicationStatus;
use SolidInvoice\LicensingBundle\Message\SendToClient;
use SolidInvoice\LicensingBundle\Model\Estimate;
use SolidInvoice\LicensingBundle\Model\Statement;
use SolidInvoice\LicensingBundle\Tariff\TariffCalculator;
use Symfony\Component\Uid\Ulid;

/**
 * Finds what is to be sent to a client: an invoice, an issued document or a statement.
 */
final readonly class ClientPapers
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClientRepository $clients,
        private ClockInterface $clock,
        private TariffCalculator $tariffs,
    ) {
    }

    /**
     * @param string $id for a statement, that of the client
     */
    public function find(string $kind, string $id, ?string $from = null, ?string $until = null): Estimate | Invoice | IssuedDocument | Statement | null
    {
        if (! Ulid::isValid($id, Ulid::FORMAT_BASE_32 | Ulid::FORMAT_BASE_58)) {
            return null;
        }

        $ulid = Ulid::fromString($id);

        if (SendToClient::ESTIMATE === $kind) {
            $application = $this->entityManager->getRepository(LicenceApplication::class)->find($ulid);

            // Once it is invoiced, the invoice says what is owed.
            return $application instanceof LicenceApplication && ApplicationStatus::Submitted === $application->getStatus()
                ? new Estimate($application, $this->tariffs->calculate($application->getLicenceType(), TariffCalculator::withChain($application->getClient(), $application->getLicenceType(), $application->getAnswers())), DateTimeImmutable::createFromInterface($this->clock->now()))
                : null;
        }

        if (SendToClient::STATEMENT === $kind) {
            $client = $this->clients->findIncludingArchived($ulid);

            return $client instanceof Client ? Statement::of($client, DateTimeImmutable::createFromInterface($this->clock->now()), $from, $until) : null;
        }

        $subject = $this->entityManager->getRepository(SendToClient::INVOICE === $kind ? Invoice::class : IssuedDocument::class)->find($ulid);

        return $subject instanceof Invoice && InvoiceStatus::Draft === $subject->getStatus() ? null : $subject;
    }
}
