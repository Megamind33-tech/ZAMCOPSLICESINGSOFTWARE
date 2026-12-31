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

namespace SolidInvoice\LicensingBundle\Command;

use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\FinanceBundle\Entity\PaymentProof;
use SolidInvoice\FinanceBundle\Entity\PaymentVerification;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\LicensingBundle\Entity\Licence;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Enum\ApplicationStatus;
use SolidInvoice\LicensingBundle\Enum\LicenceStatus;
use SolidInvoice\LicensingBundle\Message\ConfirmProvenPayment;
use SolidInvoice\LicensingBundle\Message\IssueLicence;
use SolidInvoice\LicensingBundle\Message\LicensePaidInvoice;
use SolidInvoice\LicensingBundle\Message\ReprintLicence;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidWorx\Platform\PlatformBundle\Console\Command;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use function sprintf;

/**
 * Run when the server starts, so money taken before the software did these steps by itself is not left waiting.
 * It only queues work, and running it again does no harm.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\DirectInvoiceTest
 */
#[AsCommand(
    name: 'zamcops:licences:catch-up',
    description: 'Issue the licences of invoices already paid for',
)]
final class CatchUpLicencesCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TenantManager $tenantManager,
        private readonly MessageBusInterface $bus,
        #[Autowire(env: 'bool:SOLIDINVOICE_SINGLE_OFFICE')]
        private readonly bool $singleOffice,
    ) {
        parent::__construct();
    }

    protected function handle(): int
    {
        if (! $this->singleOffice) {
            return self::SUCCESS;
        }

        $queued = 0;

        foreach ($this->entityManager->getRepository(Company::class)->findAll() as $company) {
            $queued += $this->tenantManager->runAs($company, function () use ($company): int {
                $messages = [];

                /** @var list<Payment> $payments */
                $payments = $this->entityManager->createQueryBuilder()
                    ->select('p')
                    ->from(Payment::class, 'p')
                    ->where('p.status = :status')
                    ->andWhere(sprintf('EXISTS (SELECT proof.id FROM %s proof WHERE proof.payment = p)', PaymentProof::class))
                    ->andWhere(sprintf('NOT EXISTS (SELECT v.id FROM %s v WHERE v.payment = p)', PaymentVerification::class))
                    ->setParameter('status', PaymentStatus::Captured->value)
                    ->getQuery()
                    ->getResult();

                foreach ($payments as $payment) {
                    $messages[] = new ConfirmProvenPayment($payment->getId(), $company->getId());
                }

                foreach ($this->entityManager->getRepository(Invoice::class)->findBy(['status' => InvoiceStatus::Paid]) as $invoice) {
                    if (null === $this->entityManager->getRepository(LicenceApplication::class)->findOneBy(['invoice' => $invoice])) {
                        $messages[] = new LicensePaidInvoice($invoice->getId(), $company->getId());
                    }
                }

                foreach ($this->entityManager->getRepository(LicenceApplication::class)->findBy(['status' => ApplicationStatus::Approved]) as $application) {
                    $messages[] = new IssueLicence($application->getId(), $company->getId());
                }

                foreach ($this->entityManager->getRepository(Licence::class)->findBy(['status' => LicenceStatus::Active]) as $licence) {
                    $messages[] = new ReprintLicence($licence->getId(), $company->getId());
                }

                foreach ($messages as $message) {
                    $this->bus->dispatch($message);
                }

                return \count($messages);
            });
        }

        $this->io->success(sprintf('Queued %d step(s) for licences.', $queued));

        return self::SUCCESS;
    }
}
