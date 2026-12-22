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

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\CompanyUser;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\FinanceBundle\Service\AuditTrail;
use SolidInvoice\FinanceBundle\Service\FinanceTransaction;
use SolidInvoice\LicensingBundle\Exception\LicensingException;
use Symfony\Bridge\Doctrine\Types\UlidType;
use function array_column;
use function implode;

/**
 * Who may do what in the current company, with a record of every change.
 */
final readonly class StaffRoles
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private CompanySelector $companySelector,
        private FinanceTransaction $transaction,
        private AuditTrail $audit,
    ) {
    }

    /**
     * Memberships are not covered by the tenant filter, so the company is always named here.
     *
     * @return list<CompanyUser>
     */
    public function members(): array
    {
        return $this->query()->getResult();
    }

    /**
     * @param list<StaffRole> $roles
     */
    public function assign(string $membershipId, array $roles, Actor $by): void
    {
        $this->transaction->run(function () use ($membershipId, $roles, $by): void {
            // Locked and re-read together: two administrators must not each remove the other.
            $members = $this->query()
                ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                ->setHint(Query::HINT_REFRESH, true)
                ->getResult();
            $member = null;
            $administrators = 0;

            foreach ($members as $candidate) {
                if ($candidate->getId()->toBase58() === $membershipId) {
                    $member = $candidate;
                } elseif ($candidate->hasStaffRole(StaffRole::Administrator)) {
                    ++$administrators;
                }
            }

            if (! $member instanceof CompanyUser) {
                throw LicensingException::because('That person is not a member of this company.');
            }

            if (0 === $administrators && ! \in_array(StaffRole::Administrator, $roles, true)) {
                throw LicensingException::because('There must always be at least one administrator. Make someone else administrator first.');
            }

            $before = $member->getStaffRoles();
            $member->setStaffRoles($roles);
            $this->entityManager->flush();

            if ($before !== $member->getStaffRoles()) {
                $this->audit->record('staff.roles_changed', 'User', $member->getUser()->getId()->toBase58(), $by, [
                    'member' => (string) $member->getUser()->getEmail(),
                    'before' => implode(', ', array_column($before, 'value')),
                    'after' => implode(', ', array_column($member->getStaffRoles(), 'value')),
                ]);
            }
        });
    }

    /**
     * @return Query<null, CompanyUser>
     */
    private function query(): Query
    {
        return $this->entityManager->createQueryBuilder()
            ->select('m')
            ->from(CompanyUser::class, 'm')
            ->where('m.tenant = :company')
            ->setParameter('company', $this->companySelector->getCompany(), UlidType::NAME)
            ->orderBy('m.createdAt')
            ->addOrderBy('m.id')
            ->getQuery();
    }
}
