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
use Psr\Clock\ClockInterface;
use SolidInvoice\CoreBundle\Generator\BillingIdGenerator;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Entity\Line;
use SolidInvoice\InvoiceBundle\Manager\InvoiceManager;
use SolidInvoice\InvoiceBundle\Model\Graph;
use SolidInvoice\LicensingBundle\Entity\Assessment;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use Symfony\Component\Workflow\WorkflowInterface;
use function sprintf;

/**
 * Turns an assessed fee into an upstream invoice: one line for the base fee and, if the tariff
 * has one, one line for the verified units.
 */
final readonly class LicenceInvoicer
{
    public function __construct(
        private InvoiceManager $invoiceManager,
        private BillingIdGenerator $billingIdGenerator,
        private WorkflowInterface $invoiceStateMachine,
        private ClockInterface $clock,
    ) {
    }

    public function raise(LicenceApplication $application, Assessment $assessment): Invoice
    {
        $type = $application->getLicenceType();

        $invoice = new Invoice();
        $invoice->setClient($application->getClient());
        $invoice->setInvoiceDate(DateTimeImmutable::createFromInterface($this->clock->now()));
        $invoice->setDue(DateTimeImmutable::createFromInterface($this->clock->now())->modify('+30 days'));
        $invoice->setTerms(sprintf('Licence application %s', $application->getNumber()));

        $invoice->addLine(
            new Line()
                ->setDescription(sprintf('%s: licence fee (%s)', $type->getName(), $application->getNumber()))
                ->setQty(1)
                ->setPrice($assessment->getBaseFee()),
        );

        if ($assessment->getUnitFee()->isPositive()) {
            $invoice->addLine(
                new Line()
                    ->setDescription(sprintf('%s: per %s', $type->getName(), $type->getUnitLabel()))
                    ->setQty($assessment->getVerifiedUnits())
                    ->setPrice($assessment->getUnitFee()),
            );
        }

        $invoice->setInvoiceId($this->billingIdGenerator->generate($invoice, ['field' => 'invoiceId']));
        $invoice = $this->invoiceManager->create($invoice);

        // A licence invoice is issued to the applicant straight away: a draft cannot take payments.
        if ($this->invoiceStateMachine->can($invoice, Graph::TRANSITION_ACCEPT)) {
            $this->invoiceStateMachine->apply($invoice, Graph::TRANSITION_ACCEPT);
        }

        return $invoice;
    }
}
