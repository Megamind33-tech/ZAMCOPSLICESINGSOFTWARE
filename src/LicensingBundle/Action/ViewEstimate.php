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

use SolidInvoice\CoreBundle\Response\PdfResponse;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Message\SendToClient;
use SolidInvoice\LicensingBundle\Model\Estimate;
use SolidInvoice\LicensingBundle\Repository\LicenceApplicationRepository;
use SolidInvoice\LicensingBundle\Service\ClientPapers;
use SolidInvoice\LicensingBundle\Service\EstimatePaper;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The PDF of the estimate of an application that is not invoiced yet. An old link to it leads to what has taken
 * its place: the invoice, or else the application.
 */
final readonly class ViewEstimate
{
    public function __construct(
        private ClientPapers $papers,
        private EstimatePaper $paper,
        private LicenceApplicationRepository $applications,
        private UrlGeneratorInterface $router,
    ) {
    }

    public function __invoke(LicenceApplication $application): Response
    {
        $estimate = $this->papers->find(SendToClient::ESTIMATE, (string) $application->getId());

        if ($estimate instanceof Estimate) {
            return new PdfResponse($this->paper->pdf($estimate), $this->paper->fileName($estimate));
        }

        $invoice = $this->applications->findVisibleInvoice($application);

        return new RedirectResponse($invoice instanceof Invoice
            ? $this->router->generate('_invoices_view', ['id' => $invoice->getId(), '_format' => 'pdf'])
            : $this->router->generate('_licensing_application_view', ['id' => $application->getId()?->toBase58()]));
    }
}
