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

namespace SolidInvoice\LicensingBundle\Report;

use Brick\Math\BigInteger;
use Brick\Math\Exception\MathException;
use Money\Currency;
use Mpdf\Mpdf;
use Mpdf\MpdfException;
use Mpdf\Output\Destination;
use SolidInvoice\LicensingBundle\Design\Fonts;
use SolidInvoice\MoneyBundle\Currency\CurrencyScale;
use Symfony\Contracts\Translation\TranslatorInterface;
use function array_map;
use function fclose;
use function fopen;
use function fputcsv;
use function fwrite;
use function preg_match;
use function rewind;
use function stream_get_contents;

/**
 * The report as a file: a line for every invoice, payment and reversal for a spreadsheet, and a PDF to send or file.
 *
 * @phpstan-import-type Month from IncomeReport
 */
final readonly class IncomeReportFile
{
    public function __construct(
        private TranslatorInterface $translator,
        private CurrencyScale $scale,
        private string $cacheDir,
    ) {
    }

    /**
     * @param Month $month
     */
    public function spreadsheet(array $month): string
    {
        $file = fopen('php://temp', 'r+b');
        \assert(false !== $file);
        // Without this, Excel takes the letters of names for another alphabet.
        fwrite($file, "\u{FEFF}");
        $this->line($file, array_map($this->translator->trans(...), ['licence.income.date', 'licence.income.entry', 'licence.income.number', 'label.client', 'licence.income.type', 'licence.income.method', 'licence.income.note', 'licence.income.currency', 'licence.income.invoiced', 'licence.income.received', 'licence.income.reversed']));

        foreach (['invoiced' => ['licence.income.invoice', $month['invoices']], 'received' => ['licence.income.payment', $month['payments']], 'reversed' => ['licence.income.reversal', $month['reversals']]] as $column => [$entry, $rows]) {
            foreach ($rows as $row) {
                // One line for each kind of licence, so that the lines add up in any way they are grouped.
                foreach ($row['parts'] as $part) {
                    $amount = $this->amount($part['amount'], $row['currency']);
                    $this->line($file, [
                        $row['date']->format('Y-m-d'),
                        $this->translator->trans($entry),
                        $row['number'],
                        $row['client'],
                        match ($part['type']) {
                            IncomeReport::OTHER => $this->translator->trans('licence.income.other'),
                            IncomeReport::UNUSED => $this->translator->trans('licence.income.unused'),
                            default => $part['type'],
                        },
                        $row['method'] ?? '',
                        $row['note'] ?? '',
                        $row['currency'],
                        'invoiced' === $column ? $amount : '',
                        'received' === $column ? $amount : '',
                        'reversed' === $column ? $amount : '',
                    ]);
                }
            }
        }

        rewind($file);
        $contents = (string) stream_get_contents($file);
        fclose($file);

        return $contents;
    }

    /**
     * @throws MpdfException
     */
    public function pdf(string $html): string
    {
        $pdf = new Mpdf(['tempDir' => $this->cacheDir . '/pdf', 'format' => 'A4', 'margin_left' => 14, 'margin_right' => 14, 'margin_top' => 14, 'margin_bottom' => 18, ...Fonts::forPdf()]);
        $pdf->SetHTMLFooter('<div style="text-align: right; font-size: 8pt; color: #555">{PAGENO} / {nbpg}</div>');
        $pdf->WriteHTML($html);

        return $pdf->Output('', Destination::STRING_RETURN);
    }

    /**
     * @param resource $file
     * @param list<string> $cells
     */
    private function line($file, array $cells): void
    {
        // A name that starts like a formula would be run by the spreadsheet.
        fputcsv($file, array_map(static fn (string $cell): string => 1 === preg_match('/^[=+\-@\t\r]/', $cell) ? "'" . $cell : $cell, $cells), escape: '', eol: "\r\n");
    }

    /**
     * @throws MathException
     */
    private function amount(BigInteger $amount, string $currency): string
    {
        $subunit = $this->scale->subunitFor(new Currency($currency));

        return (string) $amount->toBigDecimal()->dividedBy(10 ** $subunit, $subunit);
    }
}
