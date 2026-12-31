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

namespace SolidInvoice\LicensingBundle\EventListener;

use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\FinanceBundle\Service\PaymentProofs;
use SolidInvoice\LicensingBundle\Service\HandPayments;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidInvoice\PaymentBundle\Event\PaymentCompleteEvent;
use SolidInvoice\PaymentBundle\Event\PaymentEvents;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * A payment that Finance records on an invoice with its proof. Runs after the invoice has been marked paid.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\PaymentProofTest
 */
#[AsEventListener(event: PaymentEvents::PAYMENT_COMPLETE, priority: -20)]
final readonly class ConfirmHandPaymentListener
{
    public function __construct(
        private PaymentProofs $proofs,
        private HandPayments $handPayments,
        private Security $security,
        #[Autowire(env: 'bool:SOLIDINVOICE_SINGLE_OFFICE')]
        private bool $singleOffice,
    ) {
    }

    public function __invoke(PaymentCompleteEvent $event): void
    {
        $payment = $event->getPayment();

        if (! $this->singleOffice || PaymentStatus::Captured !== $payment->getStatus() || ! $this->security->isGranted(StaffRole::Finance->value)) {
            return;
        }

        if (null !== $this->proofs->of($payment)) {
            $this->handPayments->confirm($payment);
        }
    }
}
