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
use Money\Money;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Repository\ClientRepository;
use SolidInvoice\CoreBundle\Enum\CustomFieldTarget;
use SolidInvoice\CoreBundle\Repository\CustomFieldValueRepository;
use SolidInvoice\FinanceBundle\Entity\AuditEvent;
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\FinanceBundle\Service\AuditTrail;
use SolidInvoice\FinanceBundle\Service\FinanceTransaction;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\LicensingBundle\Entity\IssuedDocument;
use SolidInvoice\LicensingBundle\Message\SendToClient;
use SolidInvoice\LicensingBundle\Model\Statement;
use SolidInvoice\MoneyBundle\Formatter\MoneyFormatterInterface;
use SolidInvoice\PaymentBundle\Repository\PaymentMethodRepository;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Attribute\AsTwigFunction;
use function array_keys;
use function in_array;
use function preg_match;
use function preg_replace;
use function rawurlencode;
use function sprintf;
use function trim;

/**
 * Opens WhatsApp on the officer's own device with the client's number, a message and the link
 * filled in. The officer presses send there, so this system never learns whether it was sent
 * and only records that the message was opened.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\ClientWhatsAppTest
 */
final readonly class ClientWhatsApp
{
    private const string OPENED = 'client.whatsapp_opened';

    /** The contact fields that can hold a phone number, best first. */
    private const array PHONE_FIELDS = ['mobile', 'phone'];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClientRepository $clients,
        private CustomFieldValueRepository $fieldValues,
        private PaymentMethodRepository $paymentMethods,
        private DocumentLink $documentLink,
        private LicenceProgress $progress,
        private Chains $chains,
        private UrlGeneratorInterface $router,
        private MoneyFormatterInterface $money,
        private TranslatorInterface $translator,
        private AuditTrail $audit,
        private FinanceTransaction $transaction,
    ) {
    }

    /**
     * The number as WhatsApp wants it: country code first, digits only. Zambian numbers may be
     * written without the country code; others need it.
     */
    public static function normalise(string $phone): ?string
    {
        $phone = (string) preg_replace('/[\s().\/-]+/', '', $phone);

        if (1 === preg_match('/^(?:(?:\+|00)?260|0)?([579][5-8]\d{7})$/', $phone, $match)) {
            return '260' . $match[1];
        }

        return 1 === preg_match('/^(?:\+|00)(?!260)([1-9]\d{7,14})$/', $phone, $match) ? $match[1] : null;
    }

    /**
     * @return array<string, string> the number => who it belongs to
     */
    #[AsTwigFunction('whatsapp_numbers')]
    public function numbers(Invoice | IssuedDocument | Statement $subject): array
    {
        $numbers = [];

        foreach ($this->chains->readers($subject) as $client) {
            foreach ($client->getContacts() as $contact) {
                if (! $contact->getId() instanceof Ulid) {
                    continue;
                }

                $values = [];

                foreach ($this->fieldValues->findForRecord(CustomFieldTarget::CONTACT, $contact->getId()) as $value) {
                    $values[(string) $value->getField()?->getFieldKey()] = (string) $value->getValue();
                }

                foreach (self::PHONE_FIELDS as $field) {
                    $number = self::normalise($values[$field] ?? '');

                    if (null !== $number) {
                        $numbers[$number] ??= trim($contact->getFirstName() . ' ' . $contact->getLastName());
                    }
                }
            }
        }

        return $numbers;
    }

    /**
     * @return string|null where to send the officer's browser, or null when it is not a number of this client
     */
    public function open(Invoice | IssuedDocument | Statement $subject, string $number, Actor $by): ?string
    {
        // PHP turns digits-only array keys into integers.
        if (! in_array((int) $number, array_keys($this->numbers($subject)), true)) {
            return null;
        }

        $this->transaction->run(fn (): AuditEvent => $this->audit->record(
            self::OPENED,
            match (true) {
                $subject instanceof Invoice => SendToClient::INVOICE,
                $subject instanceof Statement => SendToClient::STATEMENT,
                default => SendToClient::DOCUMENT,
            },
            (string) $subject->getId()?->toBase58(),
            $by,
            ['to' => '+' . $number] + ($subject instanceof Statement ? $subject->period() : []),
        ));

        return sprintf('https://wa.me/%s?text=%s', $number, rawurlencode($this->message($subject)));
    }

    /**
     * @return array{to: string, by: string, at: \DateTimeImmutable}|null
     */
    #[AsTwigFunction('client_whatsapp')]
    public function last(Invoice | IssuedDocument | Statement $subject): ?array
    {
        $event = $this->entityManager->getRepository(AuditEvent::class)->findOneBy([
            'action' => self::OPENED,
            'subjectType' => $subject instanceof Statement ? SendToClient::STATEMENT : [SendToClient::INVOICE, SendToClient::DOCUMENT],
            'subjectId' => $subject->getId()?->toBase58(),
        ], ['sequence' => 'DESC']);

        return $event instanceof AuditEvent
            ? ['to' => (string) ($event->getPayload()['to'] ?? ''), 'by' => $event->getActorLabel(), 'at' => $event->getOccurredAt()]
            : null;
    }

    private function message(Invoice | IssuedDocument | Statement $subject): string
    {
        $parameters = [
            '%client%' => (string) $this->clientOf($subject)?->getName(),
            '%organisation%' => DocumentTemplates::DEFAULTS['organisation_name'],
        ];

        if ($subject instanceof IssuedDocument) {
            $message = $this->translator->trans('whatsapp.message.' . $subject->getKind()->value, $parameters + [
                '%number%' => $subject->getNumber(),
                '%link%' => $this->documentLink->to($subject),
                '%days%' => DocumentLink::DAYS,
            ]);
            $next = $this->progress->next($subject);

            return 'pay' !== ($next['step'] ?? null) ? $message : $message . "\n\n" . $this->translator->trans(true === $next['shops'] ? 'whatsapp.message.to_licences' : 'whatsapp.message.to_licence', [
                '%amount%' => $this->money->format(new Money((string) $next['left'], $next['invoice']->getCurrency())),
                '%link%' => $next['link'],
            ]);
        }

        if ($subject instanceof Statement) {
            return $this->translator->trans('whatsapp.message.statement', $parameters + [
                '%from%' => $subject->from->format('d M Y'),
                '%until%' => $subject->until->format('d M Y'),
                '%link%' => $this->documentLink->toStatement($subject),
                '%days%' => DocumentLink::DAYS,
            ]);
        }

        $isPayable = in_array($subject->getStatus(), [InvoiceStatus::Pending, InvoiceStatus::Overdue], true);
        $canPayOnline = $isPayable && $this->paymentMethods->getTotalMethodsConfigured(false) > 0;
        $amount = $isPayable ? $subject->getBalance() : $subject->getTotal();

        return $this->translator->trans('whatsapp.message.' . ($canPayOnline ? 'invoice_to_pay' : 'invoice'), $parameters + [
            '%number%' => $subject->getInvoiceId(),
            '%amount%' => $this->money->format(new Money((string) $amount->toBigInteger(), $subject->getCurrency())),
            '%link%' => $this->router->generate($canPayOnline ? '_payments_create' : '_view_invoice_external', ['uuid' => $subject->getUuid()], UrlGeneratorInterface::ABSOLUTE_URL),
        ]);
    }

    private function clientOf(Invoice | IssuedDocument | Statement $subject): ?Client
    {
        $client = $subject->getClient();
        $this->clients->initializeArchived($client);

        return $client;
    }
}
