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

use Brick\Math\BigNumber;
use Doctrine\ORM\EntityManagerInterface;
use Money\Currency;
use Money\Money;
use Override;
use SolidInvoice\DataGridBundle\Attributes\AsDataGrid;
use SolidInvoice\DataGridBundle\Grid;
use SolidInvoice\DataGridBundle\GridBuilder\Action\Action;
use SolidInvoice\DataGridBundle\GridBuilder\Action\EditAction;
use SolidInvoice\DataGridBundle\GridBuilder\Column\Column;
use SolidInvoice\DataGridBundle\GridBuilder\Column\MoneyColumn;
use SolidInvoice\DataGridBundle\GridBuilder\Column\StringColumn;
use SolidInvoice\DataGridBundle\GridBuilder\Query;
use SolidInvoice\DataGridBundle\Source\ORMSource;
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SortDirection;
use Symfony\Component\Translation\TranslatableMessage;

#[AsDataGrid(name: 'licensing_types_grid', title: 'Licence types')]
final class LicenceTypesGrid extends Grid
{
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
        return [
            StringColumn::new('code')
                ->label('licence.type.code'),
            StringColumn::new('name')
                ->label('label.name')
                ->linkToRoute('_licensing_type_edit', ['id' => 'id']),
            MoneyColumn::new('baseFee')
                ->label('licence.type.base_fee')
                ->searchable(false)
                ->formatValue(static fn (BigNumber $fee, LicenceType $type): Money => new Money((string) $fee, new Currency($type->getCurrency()))),
            MoneyColumn::new('unitFee')
                ->label('licence.type.unit_fee')
                ->searchable(false)
                ->formatValue(static fn (BigNumber $fee, LicenceType $type): Money => new Money((string) $fee, new Currency($type->getCurrency()))),
            StringColumn::new('unitLabel')
                ->label('licence.type.unit_label'),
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
        return [EditAction::new('_licensing_type_edit', ['id' => 'id'])];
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
