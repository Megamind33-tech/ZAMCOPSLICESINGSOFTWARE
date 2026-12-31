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
use SolidInvoice\FinanceBundle\Entity\AuditEvent;
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\FinanceBundle\Service\AuditTrail;
use SolidInvoice\FinanceBundle\Service\FinanceTransaction;
use SolidInvoice\InvoiceBundle\Email\InvoiceEmail;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\LicensingBundle\Email\EstimateEmail;
use SolidInvoice\LicensingBundle\Email\IssuedDocumentEmail;
use SolidInvoice\LicensingBundle\Email\StatementEmail;
use SolidInvoice\LicensingBundle\Entity\IssuedDocument;
use SolidInvoice\LicensingBundle\Message\SendToClient;
use SolidInvoice\LicensingBundle\Model\Estimate;
use SolidInvoice\LicensingBundle\Model\Statement;
use SolidInvoice\LicensingBundle\Report\ClientAccount;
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
 * Sends clients their invoices, receipts, licences and statements, and keeps a record of what was sent to whom.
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
        private Chains $chains,
        private DocumentStorage $storage,
        private ClientPapers $papers,
        private ClientAccount $account,
        private AuditTrail $audit,
        private EstimatePaper $estimates,
        private FinanceTransaction $transaction,
    ) {
    }

    public function queue(Estimate | Invoice | IssuedDocument | Statement $subject): void
    {
        $this->bus->dispatch(new SendToClient(
            match (true) {
                $subject instanceof Invoice => SendToClient::INVOICE,
                $subject instanceof Statement => SendToClient::STATEMENT,
                $subject instanceof Estimate => SendToClient::ESTIMATE,
                default => SendToClient::DOCUMENT,
            },
            $subject->getId(),
            $subject->getCompany()->getId(),
            ...($subject instanceof Statement ? $subject->period() : []),
        ));
    }

    /**
     * @throws TransportExceptionInterface when it is worth trying again
     */
    public function send(SendToClient $message): void
    {
        $subject = $this->papers->find($message->kind, $message->id->toBase58(), $message->from, $message->until);

        if (null === $subject) {
            return;
        }

        $to = $this->addressesOf($subject);

        if ([] === $to) {
            $this->recordFailure($message, 'The client has no contact with an email address.');

            return;
        }

        if (! $this->connection->isConnected()) {
            $this->recordFailure($message, 'No mail account is connected.');

            return;
        }

        $email = match (true) {
            $subject instanceof Invoice => new InvoiceEmail($subject),
            $subject instanceof Estimate => new EstimateEmail($subject, $this->estimates->pdf($subject), $this->estimates->fileName($subject)),
            $subject instanceof Statement => new StatementEmail($subject, $this->account->accounts($subject), $this->account->pdf($subject), $this->account->fileName($subject)),
            default => new IssuedDocumentEmail($subject, $this->storage->read($subject)),
        };
        $this->mailer->send($email->to(...$to));
        $this->record($message, self::SENT, ['to' => implode(', ', array_map(static fn (Address $address): string => $address->getAddress(), $to))]);
    }

    public function recordFailure(SendToClient $message, string $reason): void
    {
        $this->record($message, self::FAILED, ['reason' => $reason]);
    }

    /** Whether there is an address to send it to. */
    public function canEmail(Estimate | Invoice | IssuedDocument | Statement $subject): bool
    {
        return [] !== $this->addressesOf($subject);
    }

    /**
     * How the last attempt went.
     *
     * @return array{sent: bool, detail: string, at: \DateTimeImmutable}|null null when none was made yet
     */
    #[AsTwigFunction('client_mail')]
    public function last(Estimate | Invoice | IssuedDocument | Statement $subject): ?array
    {
        $event = $this->entityManager->getRepository(AuditEvent::class)->findOneBy([
            'action' => [self::SENT, self::FAILED],
            'subjectType' => match (true) {
                $subject instanceof Statement => SendToClient::STATEMENT,
                $subject instanceof Estimate => SendToClient::ESTIMATE,
                default => [SendToClient::INVOICE, SendToClient::DOCUMENT],
            },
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
        $this->transaction->run(fn (): AuditEvent => $this->audit->record($action, $message->kind, $message->id->toBase58(), new Actor('system', 'System'), $payload + (null === $message->from ? [] : ['from' => $message->from, 'until' => $message->until])));
    }

    /**
     * @return list<Address>
     */
    private function addressesOf(Estimate | Invoice | IssuedDocument | Statement $subject): array
    {
        $to = [];

        foreach ($this->chains->readers($subject) as $client) {
            foreach ($client->getContacts() as $contact) {
                $address = (string) $contact->getEmail();

                if ('' !== $address) {
                    $to[$address] ??= new Address($address, trim($contact->getFirstName() . ' ' . $contact->getLastName()));
                }
            }
        }

        return array_values($to);
    }
}
