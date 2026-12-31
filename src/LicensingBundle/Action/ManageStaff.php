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
use SolidInvoice\LicensingBundle\Service\CurrentActor;
use SolidInvoice\LicensingBundle\Service\StaffRoles;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use function array_filter;
use function array_values;

/**
 * Who holds which role. Each person is saved on their own, so two administrators working at
 * once do not undo each other's changes to somebody else.
 */
#[IsGranted(StaffRole::Administrator->value)]
final class ManageStaff extends AbstractController
{
    use ReportsRefusals;

    public function __construct(
        private readonly StaffRoles $staff,
        private readonly CurrentActor $actor,
    ) {
    }

    public function __invoke(Request $request, ?string $id = null): Response
    {
        if (null === $id) {
            return $this->render('@SolidInvoiceLicensing/staff.html.twig', ['members' => $this->staff->members(), 'roles' => StaffRole::cases()]);
        }

        if (! $this->isCsrfTokenValid('staff_roles', $request->request->getString('_token'))) {
            $this->addFlash('error', 'licence.flash.invalid_csrf');
        } elseif ($request->request->has('new_password')) {
            $this->attempt(fn () => $this->staff->setPassword($id, $request->request->getString('new_password'), $this->actor->get()), 'licence.flash.password_set');
        } elseif ($request->request->has('reset_phone')) {
            $this->attempt(fn () => $this->staff->resetSecondStep($id, $this->actor->get()), 'licence.flash.phone_code_reset');
        } else {
            $chosen = $request->request->all('roles');
            $roles = array_values(array_filter(StaffRole::cases(), static fn (StaffRole $role): bool => \in_array($role->value, $chosen, true)));
            $this->attempt(fn () => $this->staff->assign($id, $roles, $this->actor->get()), 'licence.flash.roles_saved');
        }

        return $this->redirectToRoute('_licensing_staff');
    }
}
