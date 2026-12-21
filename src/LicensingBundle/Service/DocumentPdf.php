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

    public function generate(string $html): string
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
        $mpdf->WriteHTML($html);

        return $mpdf->Output('', Destination::STRING_RETURN);
    }
}
