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
use SolidInvoice\DataGridBundle\GridBuilder\Column\MoneyColumn;
use SolidInvoice\DataGridBundle\GridBuilder\Column\StringColumn;
use SolidInvoice\DataGridBundle\GridBuilder\Query;
use SolidInvoice\DataGridBundle\Source\ORMSource;
use SolidInvoice\FinanceBundle\Entity\PaymentVerification;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SortDirection;
use Symfony\Component\Translation\TranslatableMessage;
use function sprintf;

#[AsDataGrid(name: 'licensing_payments_grid', title: 'Payments to confirm')]
final class UnconfirmedPaymentsGrid extends Grid
{
    public function entityFQCN(): string
    {
        return Payment::class;
    }

    /**
     * @return Column[]
     */
    #[Override]
    public function columns(): array
    {
        return [
            DateTimeColumn::new('completed')
                ->label('payment.receipt.payment_date')
                ->format('d F Y'),
            StringColumn::new('client')
                ->label('label.client')
                ->searchable(false)
                ->linkToRoute('_clients_view', ['id' => 'client.id']),
            StringColumn::new('invoice')
                ->label('label.invoice')
                ->searchable(false)
                ->formatValue(static fn (?Invoice $invoice): string => $invoice?->getInvoiceId() ?? ''),
            StringColumn::new('reference')
                ->label('payment.reference.label'),
            MoneyColumn::new('amount')
                ->label('payment.list.grid.amount')
                ->searchable(false)
                ->sortableField('totalAmount'),
        ];
    }

    /**
     * @return list<Action>
     */
    #[Override]
    public function actions(): array
    {
        return [ViewAction::new('_licensing_payment_view', ['id' => 'id'])];
    }

    #[Override]
    public function query(EntityManagerInterface $entityManager, Query $query): Query
    {
        $query->getQueryBuilder()
            ->select(ORMSource::ALIAS, 'client', 'invoice')
            ->leftJoin(ORMSource::ALIAS . '.client', 'client')
            ->leftJoin(ORMSource::ALIAS . '.invoice', 'invoice')
            ->andWhere(ORMSource::ALIAS . '.status = :status')
            ->andWhere(sprintf('NOT EXISTS (SELECT verification.id FROM %s verification WHERE verification.payment = %s)', PaymentVerification::class, ORMSource::ALIAS))
            ->setParameter('status', PaymentStatus::Captured->value)
            ->orderBy(ORMSource::ALIAS . '.completed', SortDirection::Descending);

        return ArchivableFilter::suspendForPermanentRecords($entityManager, $query);
    }

    #[Override]
    public function getEmptyTitle(): TranslatableMessage
    {
        return new TranslatableMessage('licence.empty.payments.title');
    }

    #[Override]
    public function getEmptyDescription(): TranslatableMessage
    {
        return new TranslatableMessage('licence.empty.payments.description');
    }

    #[Override]
    public function batchActions(): iterable
    {
        // Nothing in the licensing records may be deleted.
        return [];
    }
}
