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

use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\LicensingBundle\Action\Concerns\BillsApplications;
use SolidInvoice\LicensingBundle\Action\Concerns\ReportsRefusals;
use SolidInvoice\LicensingBundle\Entity\Licence;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Service\CurrentActor;
use SolidInvoice\LicensingBundle\Service\LicensingWorkflow;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The steps of an application that need no more than a click.
 */
final class AdvanceApplication extends AbstractController
{
    use BillsApplications;
    use ReportsRefusals;

    public function __construct(
        private readonly LicensingWorkflow $workflow,
        private readonly CurrentActor $actor,
    ) {
    }

    public function __invoke(Request $request, LicenceApplication $application, string $step): RedirectResponse
    {
        $back = $this->redirectToRoute('_licensing_application_view', ['id' => $application->getId()?->toBase58()]);

        if (! $this->isCsrfTokenValid('licence_application', $request->request->getString('_token'))) {
            $this->addFlash('error', 'licence.flash.invalid_csrf');

            return $back;
        }

        // Recording, billing, submitting and withdrawing are front-desk work that anyone on the staff may do.
        $role = match ($step) {
            'invoice' => StaffRole::Finance,
            'issue' => StaffRole::Issuer,
            default => null,
        };

        if ($role instanceof StaffRole) {
            $this->denyAccessUnlessGranted($role->value);
        }

        $by = $this->actor->get();
        $licence = null;

        match ($step) {
            'bill' => $this->attempt(fn () => $this->workflow->bill($application, $by)) && $this->sayWhereTheInvoiceWent($application),
            'submit' => $this->attempt(fn () => $this->workflow->submit($application, $by), 'licence.flash.submitted'),
            'withdraw' => $this->attempt(fn () => $this->workflow->withdraw($application, $by), 'licence.flash.withdrawn'),
            'invoice' => $this->attempt(fn () => $this->workflow->invoice($application, $by), 'licence.flash.invoiced'),
            'issue' => $this->attempt(function () use (&$licence, $application, $by): void {
                $licence = $this->workflow->issue($application, $by);
            }, 'licence.flash.issued'),
            default => throw $this->createNotFoundException(),
        };

        return $licence instanceof Licence
            ? $this->redirectToRoute('_licensing_licence_view', ['id' => $licence->getId()?->toBase58()])
            : $back;
    }
}
