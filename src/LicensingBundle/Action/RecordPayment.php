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

namespace SolidInvoice\LicensingBundle\Action;

use Brick\Math\BigNumber;
use Brick\Math\RoundingMode;
use DateTimeImmutable;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\FinanceBundle\Service\FinanceTransaction;
use SolidInvoice\FinanceBundle\Service\PaymentProofs;
use SolidInvoice\FinanceBundle\Service\PaymentRecorder;
use SolidInvoice\LicensingBundle\Action\Concerns\ReportsRefusals;
use SolidInvoice\LicensingBundle\Form\Type\RecordPaymentType;
use SolidInvoice\LicensingBundle\Service\CurrentActor;
use SolidInvoice\LicensingBundle\Service\HandPayments;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Entity\PaymentMethod;
use SolidInvoice\SettingsBundle\SystemConfig;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Records a payment that is not for one particular invoice.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\PaymentCorrectionTest
 */
#[IsGranted(StaffRole::Finance->value)]
final class RecordPayment extends AbstractController
{
    use ReportsRefusals;

    public function __construct(
        private readonly PaymentRecorder $recorder,
        private readonly SystemConfig $config,
        private readonly CurrentActor $actor,
        private readonly FinanceTransaction $transaction,
        private readonly PaymentProofs $proofs,
        private readonly HandPayments $handPayments,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $form = $this->createForm(RecordPaymentType::class, ['paidAt' => new DateTimeImmutable('today')]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{client: Client, amount: BigNumber, method: PaymentMethod, reference: string, paidAt: DateTimeImmutable, proof: UploadedFile} $data */
            $data = $form->getData();
            $payment = null;

            if ($this->attempt(function () use (&$payment, $data): void {
                $amount = BigNumber::of($data['amount'])->toScale(0, RoundingMode::HalfEven)->toBigInteger();
                $by = $this->actor->get();

                // Together or not at all: money recorded by hand always has its proof.
                $payment = $this->transaction->run(function () use ($data, $amount, $by): Payment {
                    $payment = $this->recorder->record($data['client'], $amount, $this->config->getCurrency()->getCode(), $data['method'], $data['reference'], $data['paidAt'], $by);
                    $this->proofs->attach($payment, $data['proof'], $by->label);
                    $this->handPayments->confirm($payment);

                    return $payment;
                });
            }, 'licence.flash.payment_recorded') && $payment instanceof Payment) {
                return $this->redirectToRoute('_licensing_payment_view', ['id' => $payment->getId()?->toBase58()]);
            }
        }

        return $this->render('@SolidInvoiceLicensing/payment_new.html.twig', ['form' => $form]);
    }
}
