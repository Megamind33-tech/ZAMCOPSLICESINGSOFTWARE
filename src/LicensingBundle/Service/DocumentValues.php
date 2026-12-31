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

use Brick\Math\BigInteger;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Money\Currency;
use Money\Money;
use Psr\Clock\ClockInterface;
use SolidInvoice\ClientBundle\Entity\Address;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Entity\Contact;
use SolidInvoice\FinanceBundle\Entity\PaymentAllocation;
use SolidInvoice\FinanceBundle\Entity\PaymentVerification;
use SolidInvoice\FinanceBundle\Entity\Receipt;
use SolidInvoice\FinanceBundle\Enum\ReceiptType;
use SolidInvoice\FinanceBundle\Service\AllocationLedger;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\LicensingBundle\Entity\Assessment;
use SolidInvoice\LicensingBundle\Entity\Licence;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Enum\DocumentKind;
use SolidInvoice\LicensingBundle\Enum\LicenceStatus;
use SolidInvoice\MoneyBundle\Formatter\MoneyFormatterInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use function array_filter;
use function array_map;
use function array_unique;
use function implode;
use function preg_replace;
use function rtrim;
use function sprintf;
use function str_replace;
use function trim;

/**
 * Gathers what is printed on a licence or receipt, as the strings DocumentRenderer lays out.
 */
final readonly class DocumentValues
{
    private const string DATE = 'd/m/Y';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private AllocationLedger $ledger,
        private MoneyFormatterInterface $moneyFormatter,
        private UrlGeneratorInterface $urlGenerator,
        private ClockInterface $clock,
        private LicencePeriod $period,
        private Signatures $signatures,
        #[Autowire(env: 'SOLIDINVOICE_APPLICATION_URL')]
        private string $applicationUrl,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public function forLicence(Licence $licence): array
    {
        return [
            ...$this->client($licence->getClient()),
            // Each shop's licence has to say which shop it is.
            'client' => $this->nameWithLocation($licence->getClient()),
            ...$this->signatures->pictures(),
            'number' => $licence->getNumber(),
            'licence_type' => $licence->getLicenceType()->getName(),
            'units' => (string) $licence->getUnits(),
            'unit_label' => self::unitLabel($licence),
            'valid_from' => $licence->getValidFrom()->format(self::DATE),
            'valid_until' => $licence->getValidUntil()->format(self::DATE),
            'period' => $this->period->between($licence->getValidFrom(), $licence->getValidUntil()),
            'issued_on' => $licence->getIssuedAt()->format(self::DATE),
            'issued_by' => $licence->getIssuedByLabel(),
            'status' => $licence->getStatus()->value,
            'fee_paid' => $this->fee($licence),
            'verification_code' => $licence->getVerificationCode(),
            'verification_url' => $this->verificationUrl($licence->getVerificationCode()),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function forReceipt(Receipt $receipt, string $code): array
    {
        $payment = $receipt->getPayment();
        $invoices = $this->invoices($receipt);
        $money = fn (BigInteger $amount): string => $this->money(new Money((string) $amount, new Currency($receipt->getCurrency())));
        $evidence = $this->entityManager->getRepository(PaymentVerification::class)->findOneBy(['payment' => $payment]);
        $credit = $this->positive($receipt->getAmount()->minus($receipt->getAllocatedTotal()));

        $values = [
            'number' => $receipt->getNumber(),
            'date' => $receipt->getIssuedAt()->format(self::DATE),
            'amount' => $money($receipt->getAmount()),
            'description' => implode("\n", array_map(fn (Invoice $invoice): string => $this->describe($invoice, $payment->getCompleted(), ReceiptType::Full === $receipt->getType()), $invoices)) ?: 'Payment on account',
            'invoice_number' => implode(', ', array_map(static fn (Invoice $invoice): string => $invoice->getInvoiceId(), $invoices)),
            'payment_reference' => $evidence instanceof PaymentVerification ? $evidence->getEvidenceReference() : '',
            'issued_by' => $receipt->getIssuedByLabel(),
            'credit' => $credit->isZero() ? '' : $money($credit),
            'verification_code' => $code,
            'verification_url' => $this->verificationUrl($code),
        ];

        $periods = array_unique(array_filter(array_map(fn (Invoice $invoice): string => $this->periodOf($invoice, $payment->getCompleted(), ReceiptType::Full === $receipt->getType()), $invoices)));
        $values['period'] = 1 === count($periods) ? implode('', $periods) : '';

        $client = $payment->getClient();

        if ($client instanceof Client) {
            $values += $this->client($client);
        }

        if (ReceiptType::Partial === $receipt->getType() && [] !== $invoices) {
            $total = BigInteger::sum(...array_map(static fn (Invoice $invoice): BigInteger => $invoice->getTotal()->toBigInteger(), $invoices));
            $balance = BigInteger::sum(...array_map($this->ledger->outstandingOnInvoice(...), $invoices));
            // Whatever else has been paid, so that the figures on the receipt add up.
            $earlier = $this->positive($total->minus($balance)->minus($receipt->getAllocatedTotal()));

            $values['invoice_total'] = $money($total);
            $values['previously_paid'] = $earlier->isZero() ? '' : $money($earlier);
            $values['allocated'] = $money($receipt->getAllocatedTotal());
            $values['balance'] = $money($balance);
        }

        return $values;
    }

    /**
     * Made-up particulars, to show what a template looks like.
     *
     * @return array<string, string>
     */
    public function sample(DocumentKind $kind): array
    {
        $today = $this->clock->now();
        $money = fn (int $amount): string => $this->money(new Money($amount, new Currency('ZMW')));
        $values = [
            ...$this->signatures->pictures(),
            'client' => 'Sample Client Limited',
            'contact_person' => 'Sample Person',
            'email' => 'client@example.com',
            'client_contact' => 'Sample Person, client@example.com',
            'client_address' => '1 Sample Road, Lusaka, Zambia',
            'issued_by' => 'Name of the issuing officer',
            'verification_code' => 'sample',
            'verification_url' => $this->verificationUrl('sample'),
        ];

        if (DocumentKind::Licence === $kind) {
            return $values + [
                'number' => 'ZAM-LIC-000000',
                'licence_type' => 'Restaurants',
                'units' => '90',
                'unit_label' => 'seats',
                'valid_from' => $today->format(self::DATE),
                'valid_until' => $today->modify('+12 months -1 day')->format(self::DATE),
                'period' => $this->period->between($today, $today->modify('+12 months -1 day')),
                'issued_on' => $today->format(self::DATE),
                'status' => LicenceStatus::Active->value,
                'fee_paid' => $money(211_520),
            ];
        }

        $values += [
            'period' => $this->period->between($today, $today->modify('+12 months -1 day')),
            'number' => 'ZAM-RCT-000000',
            'date' => $today->format(self::DATE),
            'amount' => $money(125_500),
            'description' => "Restaurants licence fee (ZAM-APP-000000), invoice INV-0000\nLicence period: " . $this->period->between($today, $today->modify('+12 months -1 day')),
            'invoice_number' => 'INV-0000',
            'payment_reference' => 'SAMPLE-0000',
            'credit' => '',
        ];

        return DocumentKind::Receipt === $kind ? $values : [
            ...$values,
            'amount' => $money(50_000),
            'invoice_total' => $money(125_500),
            'previously_paid' => $money(25_500),
            'allocated' => $money(50_000),
            'balance' => $money(50_000),
        ];
    }

    /**
     * A licence is only issued once it is paid for, so what was assessed is what was paid.
     */
    private function fee(Licence $licence): string
    {
        $assessment = $this->entityManager->getRepository(Assessment::class)->findOneBy(['application' => $licence->getApplication()]);

        return $assessment instanceof Assessment
            ? $this->money(new Money((string) $assessment->getTotalFee(), new Currency($assessment->getCurrency())))
            : '';
    }

    /** The office writes kwacha as K */
    private function money(Money $money): string
    {
        return (string) preg_replace('/^ZMW[\s\x{00a0}]*/u', 'K', $this->moneyFormatter->format($money));
    }

    /** The one period all licences of an invoice run for, or nothing */
    private function periodOf(Invoice $invoice, ?DateTimeImmutable $paidOn, bool $paidInFull): string
    {
        $applications = $this->entityManager->getRepository(LicenceApplication::class)->findBy(['invoice' => $invoice]);
        $periods = array_unique(array_map(fn (LicenceApplication $one): string => $this->period->describe($one, $paidOn, $paidInFull), $applications));

        return 1 === count($periods) ? implode('', $periods) : '';
    }

    /**
     * @return list<Invoice>
     */
    private function invoices(Receipt $receipt): array
    {
        $payment = $receipt->getPayment();

        if ($payment->getInvoice() instanceof Invoice) {
            return [$payment->getInvoice()];
        }

        $invoices = [];

        foreach ($this->entityManager->getRepository(PaymentAllocation::class)->findBy(['payment' => $payment], ['id' => 'ASC']) as $allocation) {
            $invoice = $allocation->getInvoice();

            if ($this->ledger->remainingOnAllocation($allocation)->isPositive() && ! \in_array($invoice, $invoices, true)) {
                $invoices[] = $invoice;
            }
        }

        return $invoices;
    }

    private function describe(Invoice $invoice, ?DateTimeImmutable $paidOn, bool $paidInFull): string
    {
        $applications = $this->entityManager->getRepository(LicenceApplication::class)->findBy(['invoice' => $invoice]);
        $application = $applications[0] ?? null;

        if (! $application instanceof LicenceApplication) {
            return sprintf('Invoice %s', $invoice->getInvoiceId());
        }

        $fee = count($applications) > 1
            ? sprintf('%s licence fees of %d premises, invoice %s', $application->getLicenceType()->getName(), count($applications), $invoice->getInvoiceId())
            : sprintf('%s licence fee (%s), invoice %s', $application->getLicenceType()->getName(), $application->getNumber(), $invoice->getInvoiceId());
        $periods = array_unique(array_map(fn (LicenceApplication $one): string => $this->period->describe($one, $paidOn, $paidInFull), $applications));

        return 1 === count($periods) ? $fee . "\nLicence period: " . implode('', $periods) : $fee;
    }

    /** The client's name, a dash, and where it is: the street and town of its first address. */
    private function nameWithLocation(Client $client): string
    {
        $name = (string) $client->getName();
        $address = $client->getAddresses()->first();

        if (! $address instanceof Address) {
            return $name;
        }

        $location = implode(', ', array_filter([trim((string) $address->getStreet1()), trim((string) $address->getCity())]));

        return '' === $location || false !== mb_stripos($name, $location) ? $name : $name . ' - ' . $location;
    }

    /**
     * @return array<string, string>
     */
    private function client(Client $client): array
    {
        $contact = $client->getContacts()->first();
        $address = $client->getAddresses()->first();
        $name = $contact instanceof Contact ? trim($contact->getFirstName() . ' ' . $contact->getLastName()) : '';
        $email = $contact instanceof Contact ? (string) $contact->getEmail() : '';

        return [
            'client' => (string) $client->getName(),
            'contact_person' => $name,
            'email' => $email,
            'client_contact' => implode(', ', array_filter([$name, $email])),
            'client_address' => $address instanceof Address ? str_replace("\n", ', ', (string) $address) : '',
        ];
    }

    /**
     * The link is printed for good, so the configured address wins over whatever host this
     * request happened to use.
     */
    private function verificationUrl(string $code): string
    {
        $parameters = ['code' => $code];

        return '' === $this->applicationUrl
            ? $this->urlGenerator->generate('_document_verify', $parameters, UrlGeneratorInterface::ABSOLUTE_URL)
            : rtrim($this->applicationUrl, '/') . $this->urlGenerator->generate('_document_verify', $parameters);
    }

    private function positive(BigInteger $amount): BigInteger
    {
        return $amount->isNegative() ? BigInteger::zero() : $amount;
    }

    private static function unitLabel(Licence $licence): string
    {
        $label = $licence->getLicenceType()->getUnitLabel();

        return match (true) {
            $licence->getUnits() === 1, $label === 'aircraft' => $label,
            $label === 'person' => 'people',
            default => $label . 's',
        };
    }
}
