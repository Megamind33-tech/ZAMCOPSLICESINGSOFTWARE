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
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Enum\ChainBilling;
use SolidInvoice\FinanceBundle\Entity\PaymentVerification;
use SolidInvoice\FinanceBundle\Repository\PaymentVerificationRepository;
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\FinanceBundle\Service\AuditTrail;
use SolidInvoice\FinanceBundle\Service\FinanceTransaction;
use SolidInvoice\FinanceBundle\Service\SeparationOfDuties;
use SolidInvoice\FinanceBundle\Service\SequenceGenerator;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\LicensingBundle\Entity\Assessment;
use SolidInvoice\LicensingBundle\Entity\Decision;
use SolidInvoice\LicensingBundle\Entity\Licence;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidInvoice\LicensingBundle\Enum\ApplicationStatus;
use SolidInvoice\LicensingBundle\Enum\LicenceStatus;
use SolidInvoice\LicensingBundle\Exception\LicensingException;
use SolidInvoice\LicensingBundle\Tariff\TariffCalculator;
use Symfony\Contracts\Translation\TranslatorInterface;
use function array_filter;
use function array_map;
use function array_values;
use function bin2hex;
use function is_int;
use function is_string;
use function random_bytes;
use function sprintf;
use function trim;

/**
 * Application → Assessment → Fee → Invoice → Approval → Issuance → Renewal/Expiry.
 *
 * Approval is a separate decision from payment. Paying an invoice never approves an application,
 * and approving one never marks anything paid. Issuance is the only step that looks at both, and
 * only when the licence type says payment is required first.
 */
final readonly class LicensingWorkflow
{
    public function __construct(
        private LicencePeriod $period,
        private EntityManagerInterface $entityManager,
        private FinanceTransaction $transaction,
        private SequenceGenerator $sequences,
        private AuditTrail $audit,
        private SeparationOfDuties $separation,
        private LicenceInvoicer $invoicer,
        private DocumentIssuer $documents,
        private PaymentVerificationRepository $verifications,
        private ClockInterface $clock,
        private TariffCalculator $tariffs,
        private LicenceAutomation $automation,
        private Chains $chains,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param array<array-key, mixed> $given what the applicant says, to be checked by the assessor
     */
    public function apply(Client $client, LicenceType $type, array $given, Actor $by, ?Licence $renews = null): LicenceApplication
    {
        if (! $type->isActive()) {
            throw LicensingException::because('This licence type is no longer offered.');
        }

        // The invoice is raised in the client's currency, so a tariff in another one would be charged at face value.
        if ($client->getCurrency()->getCode() !== $type->getCurrency()) {
            throw LicensingException::because(sprintf('This client is billed in %s, but the licence type is priced in %s.', $client->getCurrency()->getCode(), $type->getCurrency()));
        }

        if ($renews instanceof Licence && ($renews->getClient() !== $client || $renews->getLicenceType() !== $type)) {
            throw LicensingException::because('A renewal must be for the same client and licence type.');
        }

        if ($renews instanceof Licence && ! \in_array($renews->getStatus(), [LicenceStatus::Active, LicenceStatus::Expired], true)) {
            throw LicensingException::because('Only an active or expired licence can be renewed.');
        }

        $calculation = $this->tariffs->calculate($type, TariffCalculator::withChain($client, $type, $given));

        return $this->transaction->run(function () use ($client, $type, $calculation, $by, $renews): LicenceApplication {
            $number = sprintf('ZAM-APP-%06d', $this->sequences->next('application'));
            $application = new LicenceApplication($number, $client, $type, $calculation->units, $renews, $calculation->answers);
            $this->entityManager->persist($application);
            $this->entityManager->flush();
            $this->audit->record('application.created', 'LicenceApplication', $number, $by, ['units' => $calculation->units, 'type' => $type->getCode()]);

            return $application;
        });
    }

    public function submit(LicenceApplication $application, Actor $by): void
    {
        $this->transaction->run(function () use ($application, $by): void {
            $this->lock($application);
            $application->transition(ApplicationStatus::Submitted, [ApplicationStatus::Draft], $this->now());
            $this->entityManager->flush();
            $this->audit->record('application.submitted', 'LicenceApplication', $application->getNumber(), $by);
        });
    }

    /**
     * The officer who takes an application bills it there and then: nobody else has to assess or approve it. The
     * invoice goes to the client at once. The shops of a chain that pays together are invoiced from its page.
     */
    public function bill(LicenceApplication $application, Actor $officer): void
    {
        $this->transaction->run(function () use ($application, $officer): void {
            $this->lock($application);

            if (ApplicationStatus::Draft === $application->getStatus()) {
                $this->submit($application, $officer);
            }

            if (ApplicationStatus::Submitted === $application->getStatus()) {
                $this->assess($application, $application->getAnswers(), true, 'Recorded by the officer who took the application.', $officer);
            }

            if (ApplicationStatus::Assessed === $application->getStatus()) {
                if (! $this->assessmentOf($application)->isRecommended()) {
                    throw LicensingException::because('The assessor did not recommend this application, so it cannot be invoiced.');
                }

                $this->record($application, true, 'No separate approval is needed.', $officer);
            }

            if (! $application->getInvoice() instanceof Invoice && ! $this->chains->payer($application->getClient()) instanceof Client) {
                $this->invoice($application, $officer);
            }
        });
    }

    /**
     * For a client on the books: invoices the licence at the amount the officer states, with no application form and
     * no tariff. A current licence of this type that the client holds here is renewed by it. From the payment on it
     * is like any other: receipt, then licence.
     *
     * @param array<array-key, mixed> $details what the licence says besides, such as the number of rooms
     */
    public function billDirectly(Client $client, LicenceType $type, BigInteger $amount, array $details, Actor $officer): LicenceApplication
    {
        if (! $type->isActive()) {
            throw LicensingException::because('This licence type is no longer offered.');
        }

        if ($client->getCurrency()->getCode() !== $type->getCurrency()) {
            throw LicensingException::because(sprintf('This client is billed in %s, but the licence type is priced in %s.', $client->getCurrency()->getCode(), $type->getCurrency()));
        }

        if (! $amount->isPositive()) {
            throw LicensingException::because('The amount must be more than nothing.');
        }

        return $this->transaction->run(function () use ($client, $type, $amount, $details, $officer): LicenceApplication {
            $application = $this->assessedAt($client, $type, $amount, $details, $officer, 'application.created_directly', 'Amount stated by the officer on a direct invoice.');
            $this->bill($application, $officer);

            return $application;
        });
    }

    /**
     * Says which licence an invoice that already exists was for, so that no second invoice is raised. The licence
     * follows once the invoice is paid in full and the payments on it are confirmed, at once if they already are.
     *
     * @param array<array-key, mixed> $details what the licence has to say: its units, first day and billing period
     */
    public function licenseInvoice(Invoice $invoice, LicenceType $type, array $details, Actor $officer): LicenceApplication
    {
        if (! $type->isActive()) {
            throw LicensingException::because('This licence type is no longer offered.');
        }

        $client = $invoice->getClient();

        if (! $client instanceof Client || $client->getCurrency()->getCode() !== $type->getCurrency()) {
            throw LicensingException::because(sprintf('The invoice is not in %s, which the licence type is priced in.', $type->getCurrency()));
        }

        return $this->transaction->run(function () use ($invoice, $client, $type, $details, $officer): LicenceApplication {
            // Locked so that two officers cannot put two licences on one invoice.
            $this->entityManager->refresh($invoice, LockMode::PESSIMISTIC_WRITE);

            if (! \in_array($invoice->getStatus(), [InvoiceStatus::Pending, InvoiceStatus::Overdue, InvoiceStatus::Paid], true)) {
                throw LicensingException::because('A licence can only be added to an invoice that has been raised and not cancelled.');
            }

            if ($this->entityManager->getRepository(LicenceApplication::class)->findOneBy(['invoice' => $invoice]) instanceof LicenceApplication) {
                throw LicensingException::because('This invoice already has a licence.');
            }

            $total = $invoice->getTotal()->toBigInteger();

            if (! $total->isPositive()) {
                throw LicensingException::because('The amount must be more than nothing.');
            }

            $application = $this->assessedAt($client, $type, $total, $details, $officer, 'application.added_to_invoice', 'Licence added by the officer to an invoice already raised.');
            $application->attachInvoice($invoice);
            $this->entityManager->flush();
            $this->record($application, true, 'No separate approval is needed.', $officer);

            return $application;
        });
    }

    /**
     * The office sells one licence, so a fully paid invoice that names none is for that one. Does nothing while
     * money is still owed or unconfirmed, or when there is more than one licence it could be.
     */
    public function licensePaidInvoice(Invoice $invoice): void
    {
        $this->transaction->run(function () use ($invoice): void {
            $this->entityManager->refresh($invoice, LockMode::PESSIMISTIC_WRITE);

            $types = $this->entityManager->getRepository(LicenceType::class)->findBy(['active' => true], limit: 2);

            if (
                1 !== \count($types)
                || InvoiceStatus::Paid !== $invoice->getStatus()
                || $invoice->getBalance()->isPositive()
                || ! $invoice->getTotal()->toBigInteger()->isPositive()
                || $invoice->getClient()?->getCurrency()->getCode() !== $types[0]->getCurrency()
                || [] !== $this->verifications->findUnconfirmedPayments($invoice)
                || $this->entityManager->getRepository(LicenceApplication::class)->findOneBy(['invoice' => $invoice]) instanceof LicenceApplication
            ) {
                return;
            }

            $this->licenseInvoice($invoice, $types[0], [], $this->whoConfirmed($invoice));
        });
    }

    /** The officer named on a licence nobody asked for: whoever confirmed its money. */
    private function whoConfirmed(Invoice $invoice): Actor
    {
        $verification = $this->entityManager->getRepository(PaymentVerification::class)->findOneBy(['payment' => $invoice->getPayments()->toArray()], ['verifiedAt' => 'DESC']);

        return $verification instanceof PaymentVerification
            ? new Actor($verification->getVerifiedById(), $verification->getVerifiedByLabel())
            : new Actor('system', 'System');
    }

    /**
     * An application at an amount the officer states, ready to be approved and invoiced.
     *
     * @param array<array-key, mixed> $details
     */
    private function assessedAt(Client $client, LicenceType $type, BigInteger $amount, array $details, Actor $officer, string $event, string $notes): LicenceApplication
    {
        $question = $type->getUnitsQuestion();
        $units = null !== $question && is_int($details[$question] ?? null) ? $details[$question] : 1;
        $answers = array_filter($details, static fn (mixed $answer): bool => is_int($answer) || is_string($answer));

        $renews = $this->entityManager->getRepository(Licence::class)->findOneBy(['client' => $client, 'licenceType' => $type, 'status' => [LicenceStatus::Active, LicenceStatus::Expired]], ['validUntil' => 'DESC']);
        $number = sprintf('ZAM-APP-%06d', $this->sequences->next('application'));
        $application = new LicenceApplication($number, $client, $type, $units, $renews, $answers);
        $this->entityManager->persist($application);
        $this->entityManager->flush();
        $this->audit->record($event, 'LicenceApplication', $number, $officer, ['type' => $type->getCode(), 'fee' => (string) $amount]);
        $this->submit($application, $officer);

        $application->transition(ApplicationStatus::Assessed, [ApplicationStatus::Submitted]);
        $lines = [['label' => $this->translator->trans('licence.direct.fee'), 'detail' => '', 'amount' => (string) $amount]];
        $this->entityManager->persist(new Assessment($application, $officer->id, $officer->label, $units, true, $notes, $amount, BigInteger::zero(), $amount, $type->getCurrency(), $this->now(), $answers, $lines));
        $this->entityManager->flush();

        return $application;
    }

    public function withdraw(LicenceApplication $application, Actor $by): void
    {
        $this->transaction->run(function () use ($application, $by): void {
            $this->lock($application);
            $application->transition(ApplicationStatus::Withdrawn, [ApplicationStatus::Draft, ApplicationStatus::Submitted, ApplicationStatus::Assessed]);
            $this->entityManager->flush();
            $this->audit->record('application.withdrawn', 'LicenceApplication', $application->getNumber(), $by);
        });
    }

    /**
     * Records the assessor's finding and works out the fee from what they verified. The fee is a
     * snapshot: later tariff changes do not alter an application already assessed.
     *
     * @param array<array-key, mixed> $answers what the assessor found
     */
    public function assess(LicenceApplication $application, array $answers, bool $recommended, string $notes, Actor $assessor): Assessment
    {
        if ('' === trim($notes)) {
            throw LicensingException::because('Assessment notes are required.');
        }

        $calculation = $this->tariffs->calculate($application->getLicenceType(), TariffCalculator::withChain($application->getClient(), $application->getLicenceType(), $answers));

        return $this->transaction->run(function () use ($application, $recommended, $notes, $assessor, $calculation): Assessment {
            $this->lock($application);
            $application->transition(ApplicationStatus::Assessed, [ApplicationStatus::Submitted]);

            $assessment = new Assessment($application, $assessor->id, $assessor->label, $calculation->units, $recommended, $notes, $calculation->total, BigInteger::zero(), $calculation->total, $application->getLicenceType()->getCurrency(), $this->now(), $calculation->answers, $calculation->lines);
            $this->entityManager->persist($assessment);
            $this->entityManager->flush();
            $this->audit->record('application.assessed', 'LicenceApplication', $application->getNumber(), $assessor, ['verified_units' => $calculation->units, 'recommended' => $recommended, 'fee' => (string) $calculation->total]);

            return $assessment;
        });
    }

    /**
     * Raises the invoice for the assessed fee. Independent of approval: an applicant may be asked
     * to pay before, or after, the decision.
     */
    public function invoice(LicenceApplication $application, Actor $by): void
    {
        $this->transaction->run(function () use ($application, $by): void {
            $this->lock($application);
            $assessment = $this->assessmentOf($application);

            if (! \in_array($application->getStatus(), [ApplicationStatus::Assessed, ApplicationStatus::Approved], true)) {
                throw LicensingException::because(sprintf('Application %s cannot be invoiced while %s.', $application->getNumber(), $application->getStatus()->value));
            }

            $payer = $this->chains->payer($application->getClient());

            if ($payer instanceof Client) {
                throw LicensingException::because(sprintf('%s pays for all its shops together. Invoice this shop from the page of the chain.', $payer->getName()));
            }

            $invoice = $this->invoicer->raise($application->getClient(), [$assessment]);
            $application->attachInvoice($invoice);
            $this->entityManager->flush();
            $this->audit->record('application.invoiced', 'LicenceApplication', $application->getNumber(), $by, ['invoice' => (string) $invoice->getInvoiceId(), 'fee' => (string) $assessment->getTotalFee()]);
        });
    }

    /**
     * Invoices the fees of several shops to the head office that pays for them. Only approved ones, so that nobody
     * pays for a shop that is turned down afterwards. An invoice never mixes licence types: every type gets its own.
     *
     * @param list<LicenceApplication> $applications
     *
     * @return list<Invoice>
     */
    public function invoiceTogether(Client $chain, array $applications, Actor $by): array
    {
        if ([] === $applications) {
            throw LicensingException::because('Choose at least one shop.');
        }

        return $this->transaction->run(function () use ($chain, $applications, $by): array {
            if (ChainBilling::Together !== $chain->getChainBilling()) {
                throw LicensingException::because(sprintf('The shops of %s pay for themselves. Invoice each of them.', $chain->getName()));
            }

            $assessments = $invoices = [];

            foreach ($applications as $application) {
                $this->lock($application);
                $client = $application->getClient();

                if ($client !== $chain && $client->getChain() !== $chain) {
                    throw LicensingException::because(sprintf('%s is not a shop of %s.', $client->getName(), $chain->getName()));
                }

                if (ApplicationStatus::Approved !== $application->getStatus() || $application->getInvoice() instanceof Invoice) {
                    throw LicensingException::because(sprintf('Application %s is not waiting for an invoice.', $application->getNumber()));
                }

                $assessments[(string) $application->getLicenceType()->getId()][(string) $application->getId()] = $this->assessmentOf($application);
            }

            foreach ($assessments as $group) {
                $invoice = $this->invoicer->raise($chain, array_values($group));

                foreach ($group as $assessment) {
                    $application = $assessment->getApplication();
                    $application->attachInvoice($invoice);
                    $this->entityManager->flush();
                    $this->audit->record('application.invoiced', 'LicenceApplication', $application->getNumber(), $by, ['invoice' => (string) $invoice->getInvoiceId(), 'fee' => (string) $assessment->getTotalFee(), 'payer' => (string) $chain->getName()]);
                }

                $invoices[] = $invoice;
            }

            return $invoices;
        });
    }

    public function decide(LicenceApplication $application, bool $approve, string $reason, Actor $approver): Decision
    {
        if ('' === trim($reason)) {
            throw LicensingException::because('A reason is required for every decision.');
        }

        return $this->transaction->run(function () use ($application, $approve, $reason, $approver): Decision {
            $this->lock($application);
            $assessment = $this->assessmentOf($application);
            $this->separation->assertDifferent(new Actor($assessment->getAssessorId(), 'assessor'), $approver, 'approve a licence application you assessed');

            if ($approve && ! $assessment->isRecommended()) {
                throw LicensingException::because('The assessor did not recommend this application, so it cannot be approved. Reject it instead.');
            }

            return $this->record($application, $approve, $reason, $approver);
        });
    }

    /**
     * Issues the licence once the application is approved and its invoice paid in full and confirmed. Until then it
     * does nothing. The approver is the officer named on the licence: theirs is the last decision made by a person.
     */
    public function issueWhenReady(LicenceApplication $application): ?Licence
    {
        return $this->transaction->run(function () use ($application): ?Licence {
            $this->lock($application);

            // Even for a type that may be issued before payment: without one, staff decide when.
            if (ApplicationStatus::Approved !== $application->getStatus() || null !== $this->whyUnpaid($application)) {
                return null;
            }

            $decision = $this->entityManager->getRepository(Decision::class)->findOneBy(['application' => $application, 'approved' => true]);

            if (! $decision instanceof Decision) {
                return null;
            }

            return $this->issue($application, new Actor($decision->getDecidedById(), $decision->getDecidedByLabel()), new Actor('system', 'System'));
        });
    }

    /**
     * @param Actor      $issuer the officer named on the licence
     * @param Actor|null $by     who did it, when that is not the issuer
     */
    public function issue(LicenceApplication $application, Actor $issuer, ?Actor $by = null): Licence
    {
        $by ??= $issuer;

        return $this->transaction->run(function () use ($application, $issuer, $by): Licence {
            $this->lock($application);

            if (ApplicationStatus::Approved !== $application->getStatus()) {
                throw LicensingException::because(sprintf('Application %s is %s: only an approved application can be issued a licence.', $application->getNumber(), $application->getStatus()->value));
            }

            $unpaid = $application->getLicenceType()->isPaymentRequiredBeforeIssue() ? $this->whyUnpaid($application) : null;

            if (null !== $unpaid) {
                throw LicensingException::because($unpaid);
            }

            $today = $this->now()->setTime(0, 0);
            $renews = $application->getRenews();

            // Checked again here, under a lock: the licence may have been renewed or revoked since the renewal was applied for.
            if ($renews instanceof Licence) {
                $this->entityManager->refresh($renews, LockMode::PESSIMISTIC_WRITE);

                if (! \in_array($renews->getStatus(), [LicenceStatus::Active, LicenceStatus::Expired], true)) {
                    throw LicensingException::because(sprintf('Licence %s is %s and can no longer be renewed.', $renews->getNumber(), $renews->getStatus()->value));
                }
            }

            $assessment = $this->assessmentOf($application);
            [$from, $until] = $this->period->dates($application, $this->period->paidOn($application->getInvoice()) ?? $today);

            $number = sprintf('ZAM-LIC-%06d', $this->sequences->next('licence'));

            $licence = new Licence($number, bin2hex(random_bytes(16)), $application, $assessment->getVerifiedUnits(), $from, $until, $issuer->id, $issuer->label, $this->now());
            $application->transition(ApplicationStatus::Issued, [ApplicationStatus::Approved]);

            if ($renews instanceof Licence) {
                $renews->markStatus(LicenceStatus::Renewed);
            }

            $this->entityManager->persist($licence);
            $this->entityManager->flush();
            if (null !== $application->getInvoice()) {
                $this->period->writeOn($application->getInvoice());
                $this->entityManager->flush();
            }

            $this->audit->record('licence.issued', 'Licence', $number, $by, ['application' => $application->getNumber(), 'valid_until' => $until->format('Y-m-d')]);
            $this->documents->issueLicence($licence, $by);

            return $licence;
        });
    }

    public function revoke(Licence $licence, string $reason, Actor $by): void
    {
        if ('' === trim($reason)) {
            throw LicensingException::because('A reason is required to revoke a licence.');
        }

        $this->transaction->run(function () use ($licence, $reason, $by): void {
            $this->entityManager->refresh($licence, LockMode::PESSIMISTIC_WRITE);
            $licence->markStatus(LicenceStatus::Revoked);
            $this->entityManager->flush();
            $this->audit->record('licence.revoked', 'Licence', $licence->getNumber(), $by, ['reason' => $reason]);
        });
    }

    /**
     * Marks every active licence past its end date as expired. Safe to run repeatedly (cron/Messenger).
     */
    public function expireDue(Actor $by): int
    {
        $today = $this->now()->setTime(0, 0);

        return $this->transaction->run(function () use ($today, $by): int {
            $count = 0;

            foreach ($this->entityManager->getRepository(Licence::class)->findBy(['status' => LicenceStatus::Active]) as $licence) {
                if ($licence->getValidUntil() < $today) {
                    $licence->markStatus(LicenceStatus::Expired);
                    $this->audit->record('licence.expired', 'Licence', $licence->getNumber(), $by);
                    ++$count;
                }
            }

            $this->entityManager->flush();

            return $count;
        });
    }

    private function record(LicenceApplication $application, bool $approve, string $reason, Actor $approver): Decision
    {
        $application->transition($approve ? ApplicationStatus::Approved : ApplicationStatus::Rejected, [ApplicationStatus::Assessed]);

        $decision = new Decision($application, $approve, $reason, $approver->id, $approver->label, $this->now());
        $this->entityManager->persist($decision);
        $this->entityManager->flush();
        $this->audit->record($approve ? 'application.approved' : 'application.rejected', 'LicenceApplication', $application->getNumber(), $approver, ['reason' => $reason]);

        if ($approve) {
            $this->automation->queue($application);
        }

        return $decision;
    }

    /**
     * Why the invoice does not count as paid yet, or null when it does.
     */
    private function whyUnpaid(LicenceApplication $application): ?string
    {
        $invoice = $application->getInvoice();

        if (null === $invoice) {
            return 'This licence type requires payment before issue, but the application has not been invoiced.';
        }

        // Locked so that a reversal cannot reopen the invoice while the licence is being issued.
        $this->entityManager->refresh($invoice, LockMode::PESSIMISTIC_WRITE);

        return match (true) {
            // Full payment only: a part payment, however large, never releases a licence. Overpaying leaves a negative balance.
            InvoiceStatus::Paid !== $invoice->getStatus() || $invoice->getBalance()->isPositive() => 'This licence type requires payment in full before issue, and the invoice is not fully paid.',
            // An unpaid invoice can still be edited, so check that it was not lowered below the assessed fee.
            $invoice->getTotal()->toBigInteger()->isLessThan($this->feesOn($invoice)) => 'The invoice is for less than the assessed licence fee.',
            // Recording a payment marks the invoice paid, but only a confirmed one is known to have arrived.
            [] !== $this->verifications->findUnconfirmedPayments($invoice) => 'The invoice shows as paid, but a payment on it has not been confirmed yet.',
            default => null,
        };
    }

    /**
     * The invoice of a chain is for the fees of several shops.
     */
    private function feesOn(Invoice $invoice): BigInteger
    {
        return BigInteger::sum(BigInteger::zero(), ...array_map(
            fn (LicenceApplication $application): BigInteger => $this->assessmentOf($application)->getTotalFee(),
            $this->entityManager->getRepository(LicenceApplication::class)->findBy(['invoice' => $invoice]),
        ));
    }

    private function assessmentOf(LicenceApplication $application): Assessment
    {
        $assessment = $this->entityManager->getRepository(Assessment::class)->findOneBy(['application' => $application]);

        if (! $assessment instanceof Assessment) {
            throw LicensingException::because('This application has not been assessed.');
        }

        return $assessment;
    }

    /** Two people, or one double click, must not act on the same application at once. */
    private function lock(LicenceApplication $application): void
    {
        $this->entityManager->refresh($application, LockMode::PESSIMISTIC_WRITE);
    }

    private function now(): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($this->clock->now());
    }
}
