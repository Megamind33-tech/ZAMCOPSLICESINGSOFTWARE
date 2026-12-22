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

namespace SolidInvoice\LicensingBundle\DataGrid;

use Doctrine\ORM\EntityManagerInterface;
use Override;
use SolidInvoice\DataGridBundle\Attributes\AsDataGrid;
use SolidInvoice\DataGridBundle\Grid;
use SolidInvoice\DataGridBundle\GridBuilder\Action\Action;
use SolidInvoice\DataGridBundle\GridBuilder\Column\Column;
use SolidInvoice\DataGridBundle\GridBuilder\Column\DateTimeColumn;
use SolidInvoice\DataGridBundle\GridBuilder\Column\StringColumn;
use SolidInvoice\DataGridBundle\GridBuilder\Filter\ChoiceFilter;
use SolidInvoice\DataGridBundle\GridBuilder\Query;
use SolidInvoice\DataGridBundle\Source\ORMSource;
use SolidInvoice\LicensingBundle\Entity\IssuedDocument;
use SolidInvoice\LicensingBundle\Enum\DocumentKind;
use SortDirection;
use Symfony\Component\Translation\TranslatableMessage;

#[AsDataGrid(name: 'licensing_documents_grid', title: 'Issued documents')]
final class DocumentsGrid extends Grid
{
    public function entityFQCN(): string
    {
        return IssuedDocument::class;
    }

    /**
     * @return Column[]
     */
    #[Override]
    public function columns(): array
    {
        return [
            StringColumn::new('number')
                ->label('document_verification.number'),
            StringColumn::new('kind')
                ->label('document_verification.document')
                ->searchable(false)
                ->formatValue(static fn (DocumentKind $kind): TranslatableMessage => new TranslatableMessage('document_verification.kind.' . $kind->value))
                ->filter(ChoiceFilter::new('kind', [
                    DocumentKind::Licence->value => 'document_verification.kind.licence',
                    DocumentKind::Receipt->value => 'document_verification.kind.receipt',
                    DocumentKind::PartialReceipt->value => 'document_verification.kind.partial_receipt',
                ])->multiple()),
            StringColumn::new('facts')
                ->label('document_verification.issued_to')
                ->sortable(false)
                ->searchable(false)
                ->formatValue(static fn (array $facts): string => (string) ($facts['client'] ?? '')),
            DateTimeColumn::new('issuedAt')
                ->label('document_verification.date')
                ->format('d F Y'),
        ];
    }

    /**
     * @return list<Action>
     */
    #[Override]
    public function actions(): array
    {
        return [
            Action::new('_document_download', ['id' => 'id'])
                ->label('licence.action.download')
                ->icon('download'),
            Action::new('_document_verify', ['code' => 'verificationCode'])
                ->label('licence.action.verify')
                ->icon('shield-check'),
        ];
    }

    #[Override]
    public function query(EntityManagerInterface $entityManager, Query $query): Query
    {
        $query->getQueryBuilder()
            ->orderBy(ORMSource::ALIAS . '.issuedAt', SortDirection::Descending);

        return $query;
    }

    #[Override]
    public function getEmptyTitle(): TranslatableMessage
    {
        return new TranslatableMessage('licence.empty.documents.title');
    }

    #[Override]
    public function getEmptyDescription(): TranslatableMessage
    {
        return new TranslatableMessage('licence.empty.documents.description');
    }

    #[Override]
    public function batchActions(): iterable
    {
        // Nothing in the licensing records may be deleted.
        return [];
    }
}
