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

namespace SolidInvoice\FinanceBundle\Action;

use Brick\Math\BigInteger;
use Brick\Math\BigNumber;
use Brick\Math\RoundingMode;
use SolidInvoice\ClientBundle\Entity\Contact;
use SolidInvoice\ClientBundle\Repository\ClientRepository;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\FinanceBundle\Exception\FinanceException;
use SolidInvoice\FinanceBundle\Form\Type\CardPaymentType;
use SolidInvoice\FinanceBundle\Form\Type\MobileMoneyType;
use SolidInvoice\FinanceBundle\Lenco\MobileMoney;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Model\Graph;
use SolidInvoice\InvoiceBundle\Repository\InvoiceRepository;
use SolidInvoice\LicensingBundle\Service\BankDetails;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * The page behind the payment link in an invoice email: the client gives a phone number and
 * approves the payment on that phone, pays by card, or sees the account for a bank transfer. Open to anyone who has the link.
 */
final class PayByMobileMoney extends AbstractController
{
    public function __construct(
        private readonly InvoiceRepository $invoices,
        private readonly ClientRepository $clients,
        private readonly CompanySelector $companySelector,
        private readonly WorkflowInterface $invoiceStateMachine,
        private readonly MobileMoney $mobileMoney,
        private readonly BankDetails $bankDetails,
    ) {
    }

    public function __invoke(Request $request, string $uuid): Response
    {
        $invoice = Uuid::isValid($uuid) ? $this->invoices->findOneBy(['uuid' => $uuid]) : null;

        if (! $invoice instanceof Invoice) {
            throw $this->createNotFoundException();
        }

        $this->companySelector->switchCompany($invoice->getCompany()->getId());
        $this->clients->initializeArchived($invoice->getClient());

        $method = $this->mobileMoney->method();

        $bank = $this->bankDetails->rows();

        if ((null === $method && [] === $bank) || ! $this->invoiceStateMachine->can($invoice, Graph::TRANSITION_PAY)) {
            return $this->redirectToRoute('_view_invoice_external', ['uuid' => $uuid]);
        }

        $balance = $invoice->getBalance()->toBigInteger();

        if (null === $method || ([] !== $bank && 'bank' === $request->query->getString('by'))) {
            return $this->render('@SolidInvoiceFinance/bank.html.twig', ['invoice' => $invoice, 'bank' => $bank, 'choice' => null !== $method, 'card' => null !== $method && null !== $this->mobileMoney->cardKey(), 'bankShown' => true]);
        }

        $card = null !== $this->mobileMoney->cardKey();

        if ($card && 'card' === $request->query->getString('by')) {
            return $this->card($request, $invoice, $balance, [] !== $bank, (bool) ($method->getConfig()['sandbox'] ?? false));
        }

        $wanted = $request->query->getInt('amount');
        $form = $this->createForm(MobileMoneyType::class, ['amount' => $wanted > 0 && $balance->isGreaterThan($wanted) ? BigNumber::of($wanted) : $balance]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{amount: BigNumber, network: string, phone: string} $data */
            $data = $form->getData();

            try {
                $payment = $this->mobileMoney->request($invoice, $data['amount']->toBigDecimal()->toScale(0, RoundingMode::HalfEven)->toBigInteger(), $data['phone'], $data['network']);

                return $this->redirectToRoute('_mobile_money_status', ['reference' => $payment->getReference()]);
            } catch (FinanceException $e) {
                $form->addError(new FormError($e->getMessage()));
            }
        }

        return $this->render('@SolidInvoiceFinance/pay.html.twig', [
            'invoice' => $invoice,
            'form' => $form,
            'choice' => [] !== $bank || $card,
            'card' => $card,
            'bankShown' => [] !== $bank,
            'sandbox' => (bool) ($method->getConfig()['sandbox'] ?? false),
        ]);
    }

    /**
     * @param BigInteger $balance in minor units
     */
    private function card(Request $request, Invoice $invoice, BigInteger $balance, bool $bankShown, bool $sandbox): Response
    {
        $contact = $invoice->getClient()->getContacts()->first();
        $form = $this->createForm(CardPaymentType::class, ['amount' => $balance, 'email' => $contact instanceof Contact ? $contact->getEmail() : null]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{amount: BigNumber, email: string} $data */
            $data = $form->getData();

            try {
                $payment = $this->mobileMoney->openCardPayment($invoice, $data['amount']->toBigDecimal()->toScale(0, RoundingMode::HalfEven)->toBigInteger(), $data['email']);

                return $this->redirectToRoute('_card_payment', ['reference' => $payment->getReference()]);
            } catch (FinanceException $e) {
                $form->addError(new FormError($e->getMessage()));
            }
        }

        return $this->render('@SolidInvoiceFinance/card_start.html.twig', [
            'invoice' => $invoice,
            'form' => $form,
            'choice' => true,
            'card' => true,
            'bankShown' => $bankShown,
            'sandbox' => $sandbox,
        ]);
    }
}
