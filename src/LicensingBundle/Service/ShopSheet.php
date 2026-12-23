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

use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Common\Exception\OpenSpoutException;
use OpenSpout\Reader\XLSX\Options as ReaderOptions;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Options as WriterOptions;
use OpenSpout\Writer\XLSX\Writer;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Repository\ClientRepository;
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\FinanceBundle\Service\FinanceTransaction;
use SolidInvoice\LicensingBundle\Form\Type\ShopType;
use SolidInvoice\NotificationBundle\Notification\NotificationManager;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use function array_filter;
use function array_map;
use function array_values;
use function count;
use function in_array;
use function is_scalar;
use function mb_strtolower;
use function preg_match;
use function trim;

/**
 * The shops of a chain as an Excel file: one row per shop, with the same questions as the form for one shop.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\ChainTest
 */
final readonly class ShopSheet
{
    public const int MAX_SHOPS = 200;

    public function __construct(
        private Chains $chains,
        private ClientRepository $clients,
        private FormFactoryInterface $forms,
        private FinanceTransaction $transaction,
        private TranslatorInterface $translator,
        private NotificationManager $notifications,
    ) {
    }

    /**
     * Writes the empty file to fill in.
     */
    public function writeTemplate(string $path): void
    {
        $headings = array_values($this->headings());
        $writer = new Writer(new WriterOptions(DEFAULT_COLUMN_WIDTH: 28.0));
        $writer->openToFile($path);
        $writer->addRow(Row::fromValuesWithStyle($headings, new Style(fontBold: true)));
        $writer->close();
    }

    /**
     * Adds every shop in the file, or none of them when something is wrong with one. Shops of this chain that are
     * registered already are left as they are, so the same file can be used again with new shops added to it.
     *
     * @return array{added: int, known: int, problems: list<string>}
     */
    public function import(Client $chain, string $path, Actor $by): array
    {
        try {
            $rows = $this->read($path);
        } catch (OpenSpoutException) {
            $rows = null;
        }

        if (null === $rows) {
            return $this->refuse('licence.chain.upload.unreadable');
        }

        if ([] === $rows) {
            return $this->refuse('licence.chain.upload.empty');
        }

        if (count($rows) > self::MAX_SHOPS) {
            return $this->refuse('licence.chain.upload.too_many', ['%max%' => self::MAX_SHOPS]);
        }

        $registered = array_map(static fn (Client $shop): string => mb_strtolower((string) $shop->getName()), $this->chains->shops($chain));
        $new = $problems = $seen = [];
        $known = 0;

        foreach ($rows as $number => $row) {
            $name = mb_strtolower($row['name'] ?? '');

            if (in_array($name, $registered, true)) {
                ++$known;

                continue;
            }

            $form = $this->form()->submit($row);

            foreach ($form->getErrors(true) as $error) {
                $label = $this->translator->trans((string) $error->getOrigin()?->getConfig()->getOption('label'));
                $problems[] = $this->problem($number, $label . ': ' . $error->getMessage());
            }

            if (isset($seen[$name]) && '' !== $name) {
                $problems[] = $this->problem($number, $this->translator->trans('licence.chain.upload.twice', ['%name%' => $row['name'], '%row%' => $seen[$name]]));
            } elseif ('' !== $name && $this->clients->findOneByNameIncludingArchived($row['name']) instanceof Client) {
                $problems[] = $this->problem($number, $this->translator->trans('licence.chain.upload.other_client', ['%name%' => $row['name']]));
            }

            $seen[$name] ??= $number;
            $new[] = $form->getData();
        }

        if ([] === $problems) {
            $this->notifications->quietly(fn () => $this->transaction->run(function () use ($chain, $new, $by): void {
                foreach ($new as $details) {
                    $this->chains->open($chain, $details, $by);
                }
            }));
        }

        return ['added' => [] === $problems ? count($new) : 0, 'known' => $known, 'problems' => $problems];
    }

    /**
     * @return array<int, array<string, string>>|null by row number, or null when these are not the columns of the template
     */
    private function read(string $path): ?array
    {
        // Empty rows count, so that the numbers are those on the screen.
        $reader = new Reader(new ReaderOptions(SHOULD_PRESERVE_EMPTY_ROWS: true));
        $reader->open($path);

        try {
            $columns = null;
            $rows = [];
            $number = 0;

            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    ++$number;
                    $cells = array_map(static fn (mixed $cell): string => is_scalar($cell) ? trim((string) $cell) : '', $row->toArray());

                    if ([] === array_filter($cells, static fn (string $cell): bool => '' !== $cell)) {
                        continue;
                    }

                    if (null === $columns) {
                        $columns = $this->columns($cells);

                        if (null === $columns) {
                            return null;
                        }

                        continue;
                    }

                    $shop = [];

                    foreach ($columns as $field => $column) {
                        $shop[$field] = $cells[$column] ?? '';
                    }

                    // Excel drops the zero at the start of a number.
                    if (1 === preg_match('/^[579]\d{8}$/', $shop['mobile'] ?? '')) {
                        $shop['mobile'] = '0' . $shop['mobile'];
                    }

                    if ([] !== array_filter($shop, static fn (string $value): bool => '' !== $value)) {
                        $rows[$number] = $shop;
                    }

                    if (count($rows) > self::MAX_SHOPS) {
                        break;
                    }
                }

                // Only the first sheet.
                break;
            }

            return $rows;
        } finally {
            $reader->close();
        }
    }

    /**
     * @param array<array-key, string> $cells
     *
     * @return array<string, array-key>|null
     */
    private function columns(array $cells): ?array
    {
        $columns = [];

        foreach ($cells as $column => $cell) {
            foreach ($this->headings() as $field => $heading) {
                if (mb_strtolower($cell) === mb_strtolower($heading)) {
                    $columns[$field] = $column;
                }
            }
        }

        return isset($columns['name'], $columns['first_name'], $columns['email']) ? $columns : null;
    }

    /**
     * @return array<string, string>
     */
    private function headings(): array
    {
        return array_map(fn (FormInterface $field): string => $this->translator->trans((string) $field->getConfig()->getOption('label')), $this->form()->all());
    }

    /**
     * @return FormInterface<array<string, mixed>|null>
     */
    private function form(): FormInterface
    {
        return $this->forms->create(ShopType::class, null, ['csrf_protection' => false]);
    }

    private function problem(int $row, string $problem): string
    {
        return $this->translator->trans('licence.chain.upload.row', ['%row%' => $row, '%problem%' => $problem]);
    }

    /**
     * @param array<string, int> $values
     *
     * @return array{added: int, known: int, problems: list<string>}
     */
    private function refuse(string $why, array $values = []): array
    {
        return ['added' => 0, 'known' => 0, 'problems' => [$this->translator->trans($why, $values)]];
    }
}
