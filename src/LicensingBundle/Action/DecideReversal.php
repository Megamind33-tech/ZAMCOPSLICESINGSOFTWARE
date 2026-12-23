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

use SolidInvoice\ClientBundle\Repository\ClientRepository;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\CoreBundle\Security\IncomeVoter;
use SolidInvoice\FinanceBundle\Entity\ReversalRequest;
use SolidInvoice\FinanceBundle\Service\ReversalDesk;
use SolidInvoice\LicensingBundle\Action\Concerns\ReportsRefusals;
use SolidInvoice\LicensingBundle\Service\CurrentActor;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Approves or refuses the reversal of a payment that somebody else asked for.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\PaymentCorrectionTest
 */
#[IsGranted(StaffRole::Approver->value)]
final class DecideReversal extends AbstractController
{
    use ReportsRefusals;

    public function __construct(
        private readonly ReversalDesk $desk,
        private readonly ClientRepository $clients,
        private readonly CurrentActor $actor,
    ) {
    }

    public function __invoke(Request $request, ReversalRequest $reversal, string $decision): RedirectResponse
    {
        if (! $this->isCsrfTokenValid('licence_reversal', $request->request->getString('_token'))) {
            $this->addFlash('error', 'licence.flash.invalid_csrf');
        } else {
            $this->clients->initializeArchived($reversal->getPayment()->getClient());
            $by = $this->actor->get();

            'approve' === $decision
                ? $this->attempt(fn () => $this->desk->approve($reversal, $by), 'licence.flash.reversal_approved')
                : $this->attempt(fn () => $this->desk->refuse($reversal, $by), 'licence.flash.reversal_refused');
        }

        // The payment of another officer's client is open to an approver until it is decided.
        if (! $this->isGranted(IncomeVoter::VIEW)) {
            return $this->redirectToRoute('_licensing_reversals');
        }

        return $this->redirectToRoute('_licensing_payment_view', ['id' => $reversal->getPayment()->getId()?->toBase58()]);
    }
}
