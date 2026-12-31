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
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Repository\ClientRepository;
use SolidInvoice\LicensingBundle\Action\Concerns\BillsApplications;
use SolidInvoice\LicensingBundle\Action\Concerns\ReportsRefusals;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidInvoice\LicensingBundle\Form\Type\DirectInvoiceType;
use SolidInvoice\LicensingBundle\Service\CurrentActor;
use SolidInvoice\LicensingBundle\Service\LicensingWorkflow;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Ulid;

/**
 * Invoices a client on the books for a licence at the amount the officer types, without an application form.
 */
final class DirectInvoice extends AbstractController
{
    use BillsApplications;
    use ReportsRefusals;

    public function __construct(
        private readonly LicensingWorkflow $workflow,
        private readonly ClientRepository $clients,
        private readonly CurrentActor $actor,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $id = $request->query->getString('client');
        $form = $this->createForm(DirectInvoiceType::class, ['client' => Ulid::isValid($id) ? $this->clients->find(Ulid::fromString($id)) : null]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{client: Client, type: LicenceType, amount: string|int|BigNumber, answers?: array<string, mixed>} $data */
            $data = $form->getData();
            $amount = BigNumber::of($data['amount'])->toScale(0, RoundingMode::HalfEven)->toBigInteger();
            $application = null;

            if ($this->attempt(function () use (&$application, $data, $amount): void {
                $application = $this->workflow->billDirectly($data['client'], $data['type'], $amount, $data['answers'] ?? [], $this->actor->get());
            }) && $application instanceof LicenceApplication) {
                $this->sayWhereTheInvoiceWent($application);

                return $this->redirectToRoute('_licensing_application_view', ['id' => $application->getId()?->toBase58()]);
            }
        }

        return $this->render('@SolidInvoiceLicensing/invoice_direct.html.twig', ['form' => $form]);
    }
}
