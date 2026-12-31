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

use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\LicensingBundle\Action\Concerns\ReportsRefusals;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidInvoice\LicensingBundle\Form\Type\DirectInvoiceType;
use SolidInvoice\LicensingBundle\Service\CurrentActor;
use SolidInvoice\LicensingBundle\Service\LicensingWorkflow;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds a licence to an invoice raised without one, so that the client is not billed twice.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\DirectInvoiceTest
 */
final class LicenseInvoice extends AbstractController
{
    use ReportsRefusals;

    public function __construct(
        private readonly LicensingWorkflow $workflow,
        private readonly CurrentActor $actor,
    ) {
    }

    public function __invoke(Request $request, Invoice $invoice): Response
    {
        $form = $this->createForm(DirectInvoiceType::class, null, ['attach' => true]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{type: LicenceType, answers?: array<string, mixed>} $data */
            $data = $form->getData();
            $application = null;

            if ($this->attempt(function () use (&$application, $invoice, $data): void {
                $application = $this->workflow->licenseInvoice($invoice, $data['type'], $data['answers'] ?? [], $this->actor->get());
            }, 'licence.flash.licence_added') && $application instanceof LicenceApplication) {
                return $this->redirectToRoute('_licensing_application_view', ['id' => $application->getId()?->toBase58()]);
            }
        }

        return $this->render('@SolidInvoiceLicensing/invoice_licence.html.twig', ['form' => $form, 'invoice' => $invoice]);
    }
}
