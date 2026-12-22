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

use Mpdf\Mpdf;
use Mpdf\Output\Destination;

/**
 * Turns the HTML from DocumentRenderer into an A4 PDF with no page margins (the layout
 * supplies its own), so what the operator previews in the browser is what is printed and emailed.
 */
final readonly class DocumentPdf
{
    public function __construct(
        private string $cacheDir,
    ) {
    }

    /**
     * @param bool $sample prints SAMPLE across it, so that it cannot pass for an issued document
     */
    public function generate(string $html, bool $sample = false): string
    {
        return $this->build($html, $sample)->Output('', Destination::STRING_RETURN);
    }

    public function fitsOnePage(string $html): bool
    {
        return 1 === $this->build($html, false)->page;
    }

    private function build(string $html, bool $sample): Mpdf
    {
        $mpdf = new Mpdf([
            'tempDir' => $this->cacheDir . '/pdf',
            'format' => 'A4',
            'margin_left' => 0,
            'margin_right' => 0,
            'margin_top' => 0,
            'margin_bottom' => 0,
            'default_font' => 'helvetica',
        ]);
        $mpdf->SetDisplayMode('fullpage');
        $mpdf->SetProtection(['print']);

        if ($sample) {
            $mpdf->SetWatermarkText('SAMPLE');
            $mpdf->showWatermarkText = true;
        }

        $mpdf->WriteHTML($html);

        return $mpdf;
    }
}
