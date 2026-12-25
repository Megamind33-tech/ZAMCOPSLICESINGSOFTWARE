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

use DateInterval;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SolidInvoice\FinanceBundle\Entity\PaymentAllocation;
use SolidInvoice\FinanceBundle\Service\AllocationLedger;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\LicensingBundle\Entity\Assessment;
use SolidInvoice\LicensingBundle\Entity\Licence;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use function array_unique;
use function count;
use function implode;
use function preg_replace;
use function sprintf;
use function str_contains;
use function trim;

/**
 * The time a licence fee pays for: from the day of payment until the licence expires. The licence, the receipt
 * and the invoice all take it from here, so that they say the same.
 */
final readonly class LicencePeriod
{
    private const string DATE = 'd/m/Y';

    private const string LABEL = 'Licence period: ';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        private AllocationLedger $ledger,
    ) {
    }

    /**
     * The first and last day of the licence an application leads to, when payment was made on the given day.
     *
     * @return array{DateTimeImmutable, DateTimeImmutable}
     */
    public function dates(LicenceApplication $application, ?DateTimeImmutable $paidOn): array
    {
        $from = ($paidOn ?? DateTimeImmutable::createFromInterface($this->clock->now()))->setTime(0, 0);
        $answers = $this->answers($application);

        // A stand at a show is licensed for the days it is there, not for a year.
        if (isset($answers['first_day'])) {
            $from = new DateTimeImmutable((string) $answers['first_day']);
            $assessment = $this->entityManager->getRepository(Assessment::class)->findOneBy(['application' => $application]);
            $days = $assessment instanceof Assessment ? $assessment->getVerifiedUnits() : 1;

            return [$from, $from->add(new DateInterval('P' . ($days - 1) . 'D'))];
        }

        $renews = $application->getRenews();

        // Renewing before expiry carries on from the old end date, so no paid time is lost.
        if ($renews instanceof Licence && $renews->getValidUntil() >= $from) {
            $from = $renews->getValidUntil()->add(new DateInterval('P1D'));
        }

        $months = $this->months($application);

        return [$from, $from->add(new DateInterval('P' . $months . 'M'))->sub(new DateInterval('P1D'))];
    }

    /**
     * The day the last payment on an invoice was made.
     */
    public function paidOn(?Invoice $invoice): ?DateTimeImmutable
    {
        if (! $invoice instanceof Invoice) {
            return null;
        }

        $payments = $this->entityManager->getRepository(Payment::class)->findBy(['invoice' => $invoice, 'status' => PaymentStatus::Captured]);

        // Money received by bank or cash reaches an invoice through an allocation
        foreach ($this->entityManager->getRepository(PaymentAllocation::class)->findBy(['invoice' => $invoice]) as $allocation) {
            if ($this->ledger->remainingOnAllocation($allocation)->isPositive()) {
                $payments[] = $allocation->getPayment();
            }
        }

        $last = null;

        foreach ($payments as $payment) {
            $completed = $payment->getCompleted();

            if ($completed instanceof DateTimeImmutable && $completed > $last) {
                $last = $completed;
            }
        }

        return $last;
    }

    public function between(DateTimeImmutable $from, DateTimeImmutable $until): string
    {
        return sprintf('%s to %s', $from->format(self::DATE), $until->format(self::DATE));
    }

    /**
     * What to print about an application's period: the dates once they are known, otherwise how long it will be.
     *
     * @param bool $paidInFull whether the fee has been paid, so that the start is settled
     */
    public function describe(LicenceApplication $application, ?DateTimeImmutable $paidOn, bool $paidInFull): string
    {
        $licence = $this->entityManager->getRepository(Licence::class)->findOneBy(['application' => $application]);

        if ($licence instanceof Licence) {
            return $this->between($licence->getValidFrom(), $licence->getValidUntil());
        }

        if ($paidInFull || isset($this->answers($application)['first_day'])) {
            return $this->between(...$this->dates($application, $paidOn));
        }

        $months = $this->months($application);

        return $application->getRenews() instanceof Licence
            ? sprintf('%d months from the end of the current licence, or from the date of payment if that is later', $months)
            : sprintf('%d months from the date of payment', $months);
    }

    /**
     * Writes the period into the terms of the invoice, which every design of it prints.
     */
    public function writeOn(Invoice $invoice, LicenceApplication ...$applications): void
    {
        $periods = [];

        foreach ($applications ?: $this->entityManager->getRepository(LicenceApplication::class)->findBy(['invoice' => $invoice]) as $application) {
            $periods[] = $this->describe($application, $this->paidOn($invoice), false);
        }

        if ([] === $periods) {
            return;
        }

        $periods = array_unique($periods);
        $line = self::LABEL . (1 === count($periods) ? implode('', $periods) : 'as stated on each licence');
        $terms = (string) $invoice->getTerms();

        $invoice->setTerms(str_contains($terms, self::LABEL)
            ? (string) preg_replace('/^' . self::LABEL . '.*$/m', $line, $terms)
            : trim($terms . "\n" . $line));
    }

    /**
     * @return array<string, mixed>
     */
    private function answers(LicenceApplication $application): array
    {
        $assessment = $this->entityManager->getRepository(Assessment::class)->findOneBy(['application' => $application]);

        return $assessment instanceof Assessment ? $assessment->getAnswers() : [];
    }

    private function months(LicenceApplication $application): int
    {
        return 'quarterly' === ($this->answers($application)['billing'] ?? null) ? 3 : $application->getLicenceType()->getValidityMonths();
    }
}
