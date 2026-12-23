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

use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Repository\ClientRepository;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\LicensingBundle\Action\Concerns\ReportsRefusals;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Repository\LicenceApplicationRepository;
use SolidInvoice\LicensingBundle\Service\Chains;
use SolidInvoice\LicensingBundle\Service\CurrentActor;
use SolidInvoice\LicensingBundle\Service\LicensingWorkflow;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Ulid;
use function is_string;

/**
 * Invoices the chosen shops to the head office, or takes a shop out of the chain.
 */
final class AdvanceChain extends AbstractController
{
    use ReportsRefusals;

    public function __construct(
        private readonly Chains $chains,
        private readonly LicensingWorkflow $workflow,
        private readonly LicenceApplicationRepository $applications,
        private readonly ClientRepository $clients,
        private readonly CurrentActor $actor,
    ) {
    }

    public function __invoke(Request $request, Client $client, string $step): Response
    {
        $back = $this->redirectToRoute('_licensing_chain_view', ['id' => $client->getId()]);

        if ('invoice' === $step) {
            $this->denyAccessUnlessGranted(StaffRole::Finance->value);
        }

        if (! $this->isCsrfTokenValid('licence_chain', $request->request->getString('_token'))) {
            $this->addFlash('error', 'licence.flash.invalid_csrf');

            return $back;
        }

        if ('invoice' === $step) {
            $chosen = [];

            foreach ($request->request->all('applications') as $id) {
                $application = is_string($id) && Ulid::isValid($id) ? $this->applications->find(Ulid::fromString($id)) : null;

                if ($application instanceof LicenceApplication) {
                    $chosen[] = $application;
                }
            }

            $this->attempt(fn () => $this->workflow->invoiceTogether($client, $chosen, $this->actor->get()), 'licence.flash.shops_invoiced');

            return $back;
        }

        $id = $request->request->getString('shop');
        $shop = Ulid::isValid($id) ? $this->clients->findIncludingArchived(Ulid::fromString($id)) : null;

        if (! $shop instanceof Client) {
            throw $this->createNotFoundException();
        }

        $this->attempt(fn () => $this->chains->leave($client, $shop, $this->actor->get()), 'licence.flash.shop_removed');

        return $back;
    }
}
