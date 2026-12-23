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

use Brick\Math\BigInteger;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\CoreBundle\Security\IncomeVoter;
use SolidInvoice\LicensingBundle\Action\Concerns\ReportsRefusals;
use SolidInvoice\LicensingBundle\Report\OfficerCollections;
use SolidInvoice\LicensingBundle\Service\ClientOfficers;
use SolidInvoice\LicensingBundle\Service\CurrentActor;
use SolidInvoice\UserBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use function array_filter;
use function array_keys;
use function array_values;
use function is_string;

/**
 * An officer sees their own clients and what they collected. Whoever may see the income sees every officer, and
 * the administrator and the Chief Licensing Officer hand clients over here.
 *
 * @phpstan-import-type Group from OfficerCollections
 * @phpstan-import-type Sums from OfficerCollections
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\OwnClientsTest
 */
final class OfficerPage extends AbstractController
{
    use ReportsRefusals;

    public function __construct(
        private readonly OfficerCollections $collections,
        private readonly ClientOfficers $officers,
        private readonly CurrentActor $actor,
    ) {
    }

    public function __invoke(Request $request, ?string $officer = null): Response
    {
        $mayGive = $this->isGranted(StaffRole::Administrator->value) || $this->isGranted(StaffRole::ChiefLicensingOfficer->value);

        if ($request->isMethod(Request::METHOD_POST)) {
            if (! $mayGive) {
                throw $this->createAccessDeniedException();
            }

            if ($this->isCsrfTokenValid('client_officer', $request->request->getString('_token'))) {
                $chosen = array_values(array_filter($request->request->all('clients'), is_string(...)));
                $this->attempt(fn () => $this->officers->give($chosen, $request->request->getString('officer'), $this->actor->get()), 'licence.flash.clients_given');
            } else {
                $this->addFlash('error', 'licence.flash.invalid_csrf');
            }

            return $this->redirectToRoute('_licensing_officers');
        }

        if (! $this->isGranted(IncomeVoter::VIEW)) {
            $user = $this->getUser();
            \assert($user instanceof User);

            if (null !== $officer && $officer !== $user->getId()->toBase58()) {
                throw $this->createAccessDeniedException();
            }

            return $this->render('@SolidInvoiceLicensing/officer.html.twig', ['group' => $this->collections->of($user->getId()), 'officer' => null, 'names' => [], 'mayGive' => false]);
        }

        $names = $this->officers->names();
        $groups = $this->collections->all();

        if (null !== $officer) {
            if (OfficerCollections::NOBODY !== $officer && ! isset($names[$officer]) && ! isset($groups[$officer])) {
                throw new NotFoundHttpException('There is no such officer.');
            }

            return $this->render('@SolidInvoiceLicensing/officer.html.twig', ['group' => $groups[$officer] ?? ['clients' => [], 'sums' => []], 'officer' => $officer, 'names' => $names, 'mayGive' => $mayGive]);
        }

        return $this->render('@SolidInvoiceLicensing/officers.html.twig', ['groups' => $this->sorted($groups, $names), 'names' => $names, 'totals' => $this->totals($groups)]);
    }

    /**
     * @param array<string, Group> $groups
     * @param array<string, string> $names
     *
     * @return array<string, Group> in the order of the staff list, then people who left, then clients without an officer
     */
    private function sorted(array $groups, array $names): array
    {
        $sorted = [];

        foreach ([...array_keys($names), ...array_filter(array_keys($groups), static fn (string $id): bool => OfficerCollections::NOBODY !== $id), OfficerCollections::NOBODY] as $id) {
            if (isset($groups[$id])) {
                $sorted[$id] = $groups[$id];
            }
        }

        return $sorted;
    }

    /**
     * @param array<string, Group> $groups
     *
     * @return array<string, Sums>
     */
    private function totals(array $groups): array
    {
        $totals = [];

        foreach ($groups as $group) {
            foreach ($group['sums'] as $currency => $sums) {
                $totals[$currency] ??= ['month' => BigInteger::zero(), 'total' => BigInteger::zero(), 'owed' => BigInteger::zero()];

                foreach ($sums as $column => $amount) {
                    $totals[$currency][$column] = $totals[$currency][$column]->plus($amount);
                }
            }
        }

        return $totals;
    }
}
