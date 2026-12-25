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
use Money\Currency;
use Money\Money;
use Psr\Clock\ClockInterface;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\CoreBundle\Billing\LineName;
use SolidInvoice\CoreBundle\Generator\BillingIdGenerator;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Entity\Line;
use SolidInvoice\InvoiceBundle\Manager\InvoiceManager;
use SolidInvoice\InvoiceBundle\Model\Graph;
use SolidInvoice\LicensingBundle\Entity\Assessment;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\MoneyBundle\Formatter\MoneyFormatterInterface;
use Symfony\Component\Workflow\WorkflowInterface;
use function array_map;
use function count;
use function implode;
use function mb_substr;
use function sprintf;

/**
 * Turns assessed fees into an upstream invoice: for each application one line that explains how the tariff made
 * the fee. Assessments from before plain tariffs were explained too have a second one for the verified units.
 */
final readonly class LicenceInvoicer
{
    public function __construct(
        private InvoiceManager $invoiceManager,
        private BillingIdGenerator $billingIdGenerator,
        private WorkflowInterface $invoiceStateMachine,
        private ClockInterface $clock,
        private MoneyFormatterInterface $moneyFormatter,
        private ClientMail $clientMail,
        private EntityManagerInterface $entityManager,
        private LicencePeriod $period,
    ) {
    }

    /**
     * How the tariff made the fee, so the client can check it.
     *
     * @return list<string>
     */
    private function explain(Assessment $assessment): array
    {
        return array_map(
            fn (array $line): string => sprintf('%s%s: %s', $line['label'], '' === $line['detail'] ? '' : ' (' . $line['detail'] . ')', $this->moneyFormatter->format(new Money($line['amount'], new Currency($assessment->getCurrency())))),
            $assessment->getBreakdown(),
        );
    }

    /**
     * @param non-empty-list<Assessment> $assessments of one licence type, and of one client or of the shops the client pays for
     */
    public function raise(Client $client, array $assessments): Invoice
    {
        $applications = array_map(static fn (Assessment $assessment): string => $assessment->getApplication()->getNumber(), $assessments);

        $invoice = new Invoice();
        $invoice->setClient($client);
        $invoice->setInvoiceDate(DateTimeImmutable::createFromInterface($this->clock->now()));
        $invoice->setDue(DateTimeImmutable::createFromInterface($this->clock->now())->modify('+30 days'));
        $invoice->setTerms(1 === count($applications) ? sprintf('Licence application %s', $applications[0]) : sprintf('Licence fees of %d premises. Each of them gets its own licence once this invoice is paid in full.', count($applications)));

        foreach ($assessments as $assessment) {
            $this->charge($invoice, $assessment);
        }

        $invoice->setInvoiceId($this->billingIdGenerator->generate($invoice, ['field' => 'invoiceId']));
        $invoice = $this->invoiceManager->create($invoice);

        // A licence invoice is issued to the applicant straight away: a draft cannot take payments.
        if ($this->invoiceStateMachine->can($invoice, Graph::TRANSITION_ACCEPT)) {
            $this->invoiceStateMachine->apply($invoice, Graph::TRANSITION_ACCEPT);
        }

        // Only now, because accepting an invoice that has recipients emails it on the spot, while the
        // invoice is not saved for good yet. They also get the reminders.
        foreach ($client->getContacts() as $contact) {
            if ('' !== (string) $contact->getEmail()) {
                $invoice->addUser($contact);
            }
        }

        $this->period->writeOn($invoice, ...array_map(static fn (Assessment $assessment): LicenceApplication => $assessment->getApplication(), $assessments));
        $this->entityManager->flush();
        $this->clientMail->queue($invoice);

        return $invoice;
    }

    private function charge(Invoice $invoice, Assessment $assessment): void
    {
        $application = $assessment->getApplication();
        $type = $application->getLicenceType();
        // On the invoice of a head office, which shop it is comes first.
        $name = $application->getClient() === $invoice->getClient() ? $type->getName() : sprintf('%s, %s', $application->getClient()->getName(), $type->getName());

        $invoice->addLine(
            new Line()
                ->setName(mb_substr(sprintf('%s: licence fee (%s)', $name, $application->getNumber()), 0, LineName::MAX_LENGTH))
                ->setDescription(implode("\n", $this->explain($assessment)) ?: null)
                ->setQty(1)
                ->setPrice($assessment->getBaseFee()),
        );

        if ($assessment->getUnitFee()->isPositive()) {
            $invoice->addLine(
                new Line()
                    ->setDescription(sprintf('%s: per %s', $name, $type->getUnitLabel()))
                    ->setQty($assessment->getVerifiedUnits())
                    ->setPrice($assessment->getUnitFee()),
            );
        }
    }
}
