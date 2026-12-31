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

namespace SolidInvoice\LicensingBundle\Message\Handler;

use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\LicensingBundle\Message\ConfirmProvenPayment;
use SolidInvoice\LicensingBundle\Service\HandPayments;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantManager;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\DirectInvoiceTest
 */
#[AsMessageHandler]
final readonly class ConfirmProvenPaymentHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TenantManager $tenantManager,
        private HandPayments $handPayments,
        #[Autowire(env: 'bool:SOLIDINVOICE_SINGLE_OFFICE')]
        private bool $singleOffice,
    ) {
    }

    public function __invoke(ConfirmProvenPayment $message): void
    {
        $company = $this->entityManager->getRepository(Company::class)->find($message->companyId);

        if (! $this->singleOffice || ! $company instanceof Company) {
            return;
        }

        $this->tenantManager->runAs($company, function () use ($message): void {
            $payment = $this->entityManager->getRepository(Payment::class)->find($message->paymentId);

            if ($payment instanceof Payment) {
                $this->handPayments->confirm($payment, new Actor('system', 'System'));
            }
        });
    }
}
