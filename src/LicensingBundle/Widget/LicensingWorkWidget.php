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

namespace SolidInvoice\LicensingBundle\Widget;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\DashboardBundle\Widgets\WidgetInterface;
use SolidInvoice\FinanceBundle\Entity\ReversalRequest;
use SolidInvoice\FinanceBundle\Enum\ReversalRequestStatus;
use SolidInvoice\LicensingBundle\DataGrid\UnconfirmedPaymentsGrid;
use SolidInvoice\LicensingBundle\Entity\Licence;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Enum\ApplicationStatus;
use SolidInvoice\LicensingBundle\Enum\LicenceStatus;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use function sprintf;

/**
 * What is waiting for the licensing department, first on the dashboard.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\StaffScreensTest
 */
final readonly class LicensingWorkWidget implements WidgetInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return array{assess: int, approve: int, issue: int, payments: int, reversals: int, ending: int}
     */
    public function getData(): array
    {
        return [
            'assess' => $this->applications(ApplicationStatus::Submitted),
            'approve' => $this->applications(ApplicationStatus::Assessed),
            'issue' => $this->applications(ApplicationStatus::Approved),
            'payments' => $this->payments(),
            'reversals' => $this->entityManager->getRepository(ReversalRequest::class)->count(['status' => ReversalRequestStatus::Pending]),
            'ending' => $this->ending(),
        ];
    }

    public function getTemplate(): string
    {
        return '@SolidInvoiceLicensing/work_widget.html.twig';
    }

    private function applications(ApplicationStatus $status): int
    {
        return $this->entityManager->getRepository(LicenceApplication::class)->count(['status' => $status]);
    }

    /**
     * The same payments as {@see UnconfirmedPaymentsGrid}.
     */
    private function payments(): int
    {
        $filters = $this->entityManager->getFilters();
        $archivable = $filters->isEnabled('archivable');

        if ($archivable) {
            $filters->suspend('archivable');
        }

        try {
            return (int) $this->entityManager->createQueryBuilder()
                ->select('COUNT(p.id)')
                ->from(Payment::class, 'p')
                ->where('p.status = :status')
                ->andWhere(sprintf(UnconfirmedPaymentsGrid::WAITING, 'p'))
                ->setParameter('status', PaymentStatus::Captured->value)
                ->getQuery()
                ->getSingleScalarResult();
        } finally {
            if ($archivable) {
                $filters->restore('archivable');
            }
        }
    }

    private function ending(): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(l.id)')
            ->from(Licence::class, 'l')
            ->where('l.status = :status')
            ->andWhere('l.validUntil BETWEEN :today AND :soon')
            ->setParameter('status', LicenceStatus::Active->value)
            ->setParameter('today', new DateTimeImmutable('today'), Types::DATE_IMMUTABLE)
            ->setParameter('soon', new DateTimeImmutable('today +30 days'), Types::DATE_IMMUTABLE)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
