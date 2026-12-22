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
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\DataGridBundle\Attributes\AsDataGrid;
use SolidInvoice\DataGridBundle\Grid;
use SolidInvoice\DataGridBundle\GridBuilder\Action\Action;
use SolidInvoice\DataGridBundle\GridBuilder\Action\EditAction;
use SolidInvoice\DataGridBundle\GridBuilder\Column\Column;
use SolidInvoice\DataGridBundle\GridBuilder\Column\StringColumn;
use SolidInvoice\DataGridBundle\GridBuilder\Query;
use SolidInvoice\DataGridBundle\Source\ORMSource;
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidInvoice\LicensingBundle\Tariff\Tariff;
use SortDirection;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Translation\TranslatableMessage;
use function strtolower;

#[AsDataGrid(name: 'licensing_types_grid', title: 'Licence types')]
final class LicenceTypesGrid extends Grid
{
    public function __construct(
        private readonly Security $security,
    ) {
    }

    public function entityFQCN(): string
    {
        return LicenceType::class;
    }

    /**
     * @return Column[]
     */
    #[Override]
    public function columns(): array
    {
        $name = StringColumn::new('name')->label('label.name');

        return [
            StringColumn::new('code')
                ->label('licence.type.code'),
            $this->canEdit() ? $name->linkToRoute('_licensing_type_edit', ['id' => 'id']) : $name,
            StringColumn::new('tariff')
                ->label('licence.type.basis')
                ->searchable(false)
                ->sortable(false)
                ->formatValue(static fn (?Tariff $tariff, LicenceType $type): TranslatableMessage => new TranslatableMessage('licence.basis.' . strtolower($tariff->value ?? 'plain'), ['%unit%' => $type->getUnitLabel()])),
            StringColumn::new('validityMonths')
                ->label('licence.type.validity_months')
                ->searchable(false),
            StringColumn::new('active')
                ->label('licence.type.active')
                ->searchable(false)
                ->formatValue(static fn (bool $active): TranslatableMessage => new TranslatableMessage($active ? 'label.yes' : 'label.no')),
        ];
    }

    /**
     * @return list<Action>
     */
    #[Override]
    public function actions(): array
    {
        return $this->canEdit() ? [EditAction::new('_licensing_type_edit', ['id' => 'id'])] : [];
    }

    private function canEdit(): bool
    {
        return $this->security->isGranted(StaffRole::ChiefLicensingOfficer->value);
    }

    #[Override]
    public function query(EntityManagerInterface $entityManager, Query $query): Query
    {
        $query->getQueryBuilder()
            ->orderBy(ORMSource::ALIAS . '.active', SortDirection::Descending);

        return $query;
    }

    #[Override]
    public function getEmptyTitle(): TranslatableMessage
    {
        return new TranslatableMessage('licence.empty.types.title');
    }

    #[Override]
    public function getEmptyDescription(): TranslatableMessage
    {
        return new TranslatableMessage('licence.empty.types.description');
    }

    #[Override]
    public function batchActions(): iterable
    {
        // Nothing in the licensing records may be deleted.
        return [];
    }
}
