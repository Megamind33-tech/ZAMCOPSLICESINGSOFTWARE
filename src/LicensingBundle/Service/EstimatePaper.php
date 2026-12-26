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

namespace SolidInvoice\LicensingBundle\Service;

use Mpdf\MpdfException;
use SolidInvoice\LicensingBundle\Model\Estimate;
use SolidInvoice\LicensingBundle\Report\IncomeReportFile;
use Twig\Environment;
use Twig\Error\Error;
use function sprintf;
use function strtolower;

/**
 * The PDF of an estimate.
 */
final readonly class EstimatePaper
{
    public function __construct(
        private IncomeReportFile $file,
        private Environment $twig,
    ) {
    }

    /**
     * @throws Error
     * @throws MpdfException
     */
    public function pdf(Estimate $estimate): string
    {
        return $this->file->pdf($this->twig->render('@SolidInvoiceLicensing/estimate_pdf.html.twig', ['estimate' => $estimate]));
    }

    public function fileName(Estimate $estimate): string
    {
        return sprintf('zamcops-estimate-%s.pdf', strtolower($estimate->application->getNumber()));
    }
}
