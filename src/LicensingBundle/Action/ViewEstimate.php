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
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Message\SendToClient;
use SolidInvoice\LicensingBundle\Model\Estimate;
use SolidInvoice\LicensingBundle\Service\ClientPapers;
use SolidInvoice\LicensingBundle\Service\EstimatePaper;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The PDF of the estimate of an application that is not invoiced yet.
 */
final readonly class ViewEstimate
{
    public function __construct(
        private ClientPapers $papers,
        private EstimatePaper $paper,
    ) {
    }

    public function __invoke(LicenceApplication $application): PdfResponse
    {
        $estimate = $this->papers->find(SendToClient::ESTIMATE, (string) $application->getId());

        if (! $estimate instanceof Estimate) {
            throw new NotFoundHttpException();
        }

        return new PdfResponse($this->paper->pdf($estimate), $this->paper->fileName($estimate));
    }
}
