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
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Repository\ClientRepository;
use SolidInvoice\FinanceBundle\Entity\AuditEvent;
use SolidInvoice\FinanceBundle\Entity\Receipt;
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\FinanceBundle\Service\AuditTrail;
use SolidInvoice\FinanceBundle\Service\FinanceTransaction;
use SolidInvoice\InvoiceBundle\Email\InvoiceEmail;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\LicensingBundle\Email\IssuedDocumentEmail;
use SolidInvoice\LicensingBundle\Entity\IssuedDocument;
use SolidInvoice\LicensingBundle\Entity\Licence;
use SolidInvoice\LicensingBundle\Message\SendToClient;
use SolidInvoice\MailerBundle\Service\MailConnection;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Mime\Address;
use Twig\Attribute\AsTwigFunction;
use function array_map;
use function array_values;
use function implode;
use function trim;

/**
 * Sends clients their invoices, receipts and licences, and keeps a record of what was sent to whom.
 */
final readonly class ClientMail
{
    private const string SENT = 'client.emailed';

    private const string FAILED = 'client.email_failed';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
        private MailerInterface $mailer,
        private MailConnection $connection,
        private ClientRepository $clients,
        private DocumentStorage $storage,
        private AuditTrail $audit,
        private FinanceTransaction $transaction,
    ) {
    }

    public function queue(Invoice | IssuedDocument $subject): void
    {
        $this->bus->dispatch(new SendToClient(
            $subject instanceof Invoice ? SendToClient::INVOICE : SendToClient::DOCUMENT,
            $subject->getId(),
            $subject->getCompany()->getId(),
        ));
    }

    /**
     * @throws TransportExceptionInterface when it is worth trying again
     */
    public function send(SendToClient $message): void
    {
        $subject = $this->entityManager->getRepository(SendToClient::INVOICE === $message->kind ? Invoice::class : IssuedDocument::class)->find($message->id);

        if (! $subject instanceof Invoice && ! $subject instanceof IssuedDocument) {
            return;
        }

        $client = $this->clientOf($subject);
        $this->clients->initializeArchived($client);
        $to = $this->addressesOf($client);

        if ([] === $to) {
            $this->recordFailure($message, 'The client has no contact with an email address.');

            return;
        }

        if (! $this->connection->isConnected()) {
            $this->recordFailure($message, 'No mail account is connected.');

            return;
        }

        $email = $subject instanceof Invoice ? new InvoiceEmail($subject) : new IssuedDocumentEmail($subject, $this->storage->read($subject));
        $this->mailer->send($email->to(...$to));
        $this->record($message, self::SENT, ['to' => implode(', ', array_map(static fn (Address $address): string => $address->getAddress(), $to))]);
    }

    public function recordFailure(SendToClient $message, string $reason): void
    {
        $this->record($message, self::FAILED, ['reason' => $reason]);
    }

    /**
     * How the last attempt went.
     *
     * @return array{sent: bool, detail: string, at: \DateTimeImmutable}|null null when none was made yet
     */
    #[AsTwigFunction('client_mail')]
    public function last(Invoice | IssuedDocument $subject): ?array
    {
        $event = $this->entityManager->getRepository(AuditEvent::class)->findOneBy([
            'action' => [self::SENT, self::FAILED],
            'subjectId' => $subject->getId()?->toBase58(),
        ], ['sequence' => 'DESC']);

        if (! $event instanceof AuditEvent) {
            return null;
        }

        $isSent = self::SENT === $event->getAction();

        return ['sent' => $isSent, 'detail' => (string) ($event->getPayload()[$isSent ? 'to' : 'reason'] ?? ''), 'at' => $event->getOccurredAt()];
    }

    /**
     * @param array<string, scalar|null> $payload
     */
    private function record(SendToClient $message, string $action, array $payload): void
    {
        $this->transaction->run(fn (): AuditEvent => $this->audit->record($action, $message->kind, $message->id->toBase58(), new Actor('system', 'System'), $payload));
    }

    private function clientOf(Invoice | IssuedDocument $subject): ?Client
    {
        return match (true) {
            $subject instanceof Invoice => $subject->getClient(),
            $subject->getLicence() instanceof Licence => $subject->getLicence()->getClient(),
            $subject->getReceipt() instanceof Receipt => $subject->getReceipt()->getPayment()->getClient(),
            default => null,
        };
    }

    /**
     * @return list<Address>
     */
    private function addressesOf(?Client $client): array
    {
        $to = [];

        foreach ($client?->getContacts() ?? [] as $contact) {
            $address = (string) $contact->getEmail();

            if ('' !== $address) {
                $to[$address] = new Address($address, trim($contact->getFirstName() . ' ' . $contact->getLastName()));
            }
        }

        return array_values($to);
    }
}
