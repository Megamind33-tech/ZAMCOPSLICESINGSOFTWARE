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

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use SolidInvoice\LicensingBundle\Report\IncomeReport;
use SolidInvoice\LicensingBundle\Report\IncomeReportFile;
use SolidInvoice\LicensingBundle\Security\IncomeVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use function preg_match;

/**
 * The income of one month, and of the year it is in: on the screen, as a spreadsheet or as a PDF.
 */
#[IsGranted(IncomeVoter::VIEW)]
final class IncomeReportPage extends AbstractController
{
    public function __construct(
        private readonly IncomeReport $report,
        private readonly IncomeReportFile $file,
        private readonly ClockInterface $clock,
    ) {
    }

    public function __invoke(Request $request, ?string $month = null, string $format = 'html'): Response
    {
        $zone = new DateTimeZone(IncomeReport::TIME_ZONE);
        $current = DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($zone)->modify('first day of this month midnight');
        $chosen = $request->query->getString('month');

        // What the month field on the page sends
        if (1 === preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', $chosen)) {
            return $this->redirectToRoute('_licensing_income', ['month' => $chosen]);
        }

        $shown = null === $month ? $current : new DateTimeImmutable($month . '-01', $zone);

        if ($shown > $current) {
            return $this->redirectToRoute('_licensing_income');
        }

        $year = $this->report->year((int) $shown->format('Y'));
        $values = [
            'report' => $year['months'][(int) $shown->format('n')],
            'year' => $year,
            'current' => $current,
            'unconfirmed' => $this->report->unconfirmed($shown),
        ];

        if ('html' === $format) {
            return $this->render('@SolidInvoiceLicensing/income.html.twig', $values);
        }

        return new Response(
            'csv' === $format ? $this->file->spreadsheet($values['report']) : $this->file->pdf($this->renderView('@SolidInvoiceLicensing/income_pdf.html.twig', $values)),
            headers: [
                'Content-Type' => 'csv' === $format ? 'text/csv; charset=UTF-8' : 'application/pdf',
                'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, 'zamcops-income-' . $shown->format('Y-m') . '.' . $format),
                'Cache-Control' => 'no-store, private',
            ],
        );
    }
}
