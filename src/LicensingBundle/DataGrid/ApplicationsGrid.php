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
use SolidInvoice\CoreBundle\Doctrine\Filter\ArchivableFilter;
use SolidInvoice\DataGridBundle\Attributes\AsDataGrid;
use SolidInvoice\DataGridBundle\Grid;
use SolidInvoice\DataGridBundle\GridBuilder\Action\Action;
use SolidInvoice\DataGridBundle\GridBuilder\Action\ViewAction;
use SolidInvoice\DataGridBundle\GridBuilder\Column\Column;
use SolidInvoice\DataGridBundle\GridBuilder\Column\DateTimeColumn;
use SolidInvoice\DataGridBundle\GridBuilder\Column\StringColumn;
use SolidInvoice\DataGridBundle\GridBuilder\Filter\ChoiceFilter;
use SolidInvoice\DataGridBundle\GridBuilder\Query;
use SolidInvoice\DataGridBundle\Source\ORMSource;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidInvoice\LicensingBundle\Enum\ApplicationStatus;
use SortDirection;
use Symfony\Component\Translation\TranslatableMessage;
use function array_column;
use function array_map;

#[AsDataGrid(name: 'licensing_applications_grid', title: 'Licence applications')]
final class ApplicationsGrid extends Grid
{
    public function entityFQCN(): string
    {
        return LicenceApplication::class;
    }

    /**
     * @return Column[]
     */
    #[Override]
    public function columns(): array
    {
        return [
            StringColumn::new('number')
                ->label('licence.field.application_number')
                ->linkToRoute('_licensing_application_view', ['id' => 'id']),
            StringColumn::new('client')
                ->label('label.client')
                ->searchable(false)
                ->linkToRoute('_clients_view', ['id' => 'client.id']),
            StringColumn::new('licenceType')
                ->label('licence.field.type')
                ->searchable(false)
                ->formatValue(static fn (LicenceType $type): string => $type->getName()),
            StringColumn::new('status')
                ->label('label.status')
                ->searchable(false)
                ->twigFunction('status_label')
                ->filter(ChoiceFilter::new('status', array_column(array_map(static fn (ApplicationStatus $status): array => [$status->value, $status->getLabel()], ApplicationStatus::cases()), 1, 0))->multiple()),
            DateTimeColumn::new('submittedAt')
                ->label('licence.field.submitted_at')
                ->format('d F Y'),
        ];
    }

    /**
     * @return list<Action>
     */
    #[Override]
    public function actions(): array
    {
        return [ViewAction::new('_licensing_application_view', ['id' => 'id'])];
    }

    #[Override]
    public function query(EntityManagerInterface $entityManager, Query $query): Query
    {
        $query->getQueryBuilder()
            ->select(ORMSource::ALIAS, 'client', 'licenceType')
            ->leftJoin(ORMSource::ALIAS . '.client', 'client')
            ->leftJoin(ORMSource::ALIAS . '.licenceType', 'licenceType')
            ->orderBy(ORMSource::ALIAS . '.number', SortDirection::Descending);

        return ArchivableFilter::suspendForPermanentRecords($entityManager, $query);
    }

    #[Override]
    public function getEmptyTitle(): TranslatableMessage
    {
        return new TranslatableMessage('licence.empty.applications.title');
    }

    #[Override]
    public function getEmptyDescription(): TranslatableMessage
    {
        return new TranslatableMessage('licence.empty.applications.description');
    }

    #[Override]
    public function batchActions(): iterable
    {
        // Nothing in the licensing records may be deleted.
        return [];
    }
}
