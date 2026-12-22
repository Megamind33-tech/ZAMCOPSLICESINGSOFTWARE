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
use SolidInvoice\LicensingBundle\Action\Concerns\ReportsRefusals;
use SolidInvoice\LicensingBundle\Entity\Licence;
use SolidInvoice\LicensingBundle\Service\CurrentActor;
use SolidInvoice\LicensingBundle\Service\LicensingWorkflow;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(StaffRole::Approver->value)]
final class RevokeLicence extends AbstractController
{
    use ReportsRefusals;

    public function __construct(
        private readonly LicensingWorkflow $workflow,
        private readonly CurrentActor $actor,
    ) {
    }

    public function __invoke(Request $request, Licence $licence): RedirectResponse
    {
        if ($this->isCsrfTokenValid('revoke_licence', $request->request->getString('_token'))) {
            $this->attempt(fn () => $this->workflow->revoke($licence, $request->request->getString('reason'), $this->actor->get()), 'licence.flash.revoked');
        } else {
            $this->addFlash('error', 'licence.flash.invalid_csrf');
        }

        return $this->redirectToRoute('_licensing_licence_view', ['id' => $licence->getId()?->toBase58()]);
    }
}
