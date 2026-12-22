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

use Brick\Math\BigInteger;
use Doctrine\ORM\EntityManagerInterface;
use Money\Currency;
use Money\Money;
use Override;
use SolidInvoice\CoreBundle\Doctrine\Filter\ArchivableFilter;
use SolidInvoice\DataGridBundle\Attributes\AsDataGrid;
use SolidInvoice\DataGridBundle\Grid;
use SolidInvoice\DataGridBundle\GridBuilder\Action\Action;
use SolidInvoice\DataGridBundle\GridBuilder\Action\ViewAction;
use SolidInvoice\DataGridBundle\GridBuilder\Column\Column;
use SolidInvoice\DataGridBundle\GridBuilder\Column\DateTimeColumn;
use SolidInvoice\DataGridBundle\GridBuilder\Column\MoneyColumn;
use SolidInvoice\DataGridBundle\GridBuilder\Column\StringColumn;
use SolidInvoice\DataGridBundle\GridBuilder\Filter\ChoiceFilter;
use SolidInvoice\DataGridBundle\GridBuilder\Query;
use SolidInvoice\DataGridBundle\Source\ORMSource;
use SolidInvoice\FinanceBundle\Entity\ReversalRequest;
use SolidInvoice\FinanceBundle\Enum\ReversalRequestStatus;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SortDirection;
use Symfony\Component\Translation\TranslatableMessage;
use function array_column;
use function array_map;

#[AsDataGrid(name: 'licensing_reversals_grid', title: 'Reversals')]
final class ReversalsGrid extends Grid
{
    public function entityFQCN(): string
    {
        return ReversalRequest::class;
    }

    /**
     * @return Column[]
     */
    #[Override]
    public function columns(): array
    {
        return [
            DateTimeColumn::new('requestedAt')
                ->label('licence.reversal.requested_at')
                ->format('d F Y'),
            StringColumn::new('payment')
                ->label('label.client')
                ->searchable(false)
                ->sortable(false)
                ->formatValue(static fn (Payment $payment): string => (string) $payment->getClient()?->getName()),
            MoneyColumn::new('amount')
                ->label('payment.list.grid.amount')
                ->searchable(false)
                ->formatValue(static fn (BigInteger $amount, ReversalRequest $request): Money => new Money((string) $amount, new Currency($request->getCurrency()))),
            StringColumn::new('reason')
                ->label('licence.field.reason'),
            StringColumn::new('requestedByLabel')
                ->label('licence.reversal.requested_by'),
            StringColumn::new('status')
                ->label('label.status')
                ->searchable(false)
                ->twigFunction('status_label')
                ->filter(ChoiceFilter::new('status', array_column(array_map(static fn (ReversalRequestStatus $status): array => [$status->value, $status->getLabel()], ReversalRequestStatus::cases()), 1, 0))->multiple()),
            StringColumn::new('decidedByLabel')
                ->label('licence.reversal.decided_by'),
        ];
    }

    /**
     * @return list<Action>
     */
    #[Override]
    public function actions(): array
    {
        return [ViewAction::new('_licensing_payment_view', ['id' => 'paymentId'])];
    }

    #[Override]
    public function query(EntityManagerInterface $entityManager, Query $query): Query
    {
        $query->getQueryBuilder()
            ->select(ORMSource::ALIAS, 'payment', 'client')
            ->join(ORMSource::ALIAS . '.payment', 'payment')
            ->leftJoin('payment.client', 'client')
            ->orderBy(ORMSource::ALIAS . '.requestedAt', SortDirection::Descending);

        return ArchivableFilter::suspendForPermanentRecords($entityManager, $query);
    }

    #[Override]
    public function getEmptyTitle(): TranslatableMessage
    {
        return new TranslatableMessage('licence.empty.reversals.title');
    }

    #[Override]
    public function getEmptyDescription(): TranslatableMessage
    {
        return new TranslatableMessage('licence.empty.reversals.description');
    }

    #[Override]
    public function batchActions(): iterable
    {
        // Nothing in the licensing records may be deleted.
        return [];
    }
}
