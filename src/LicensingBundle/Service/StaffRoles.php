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
use SensitiveParameter;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\CompanyUser;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\FinanceBundle\Service\AuditTrail;
use SolidInvoice\FinanceBundle\Service\FinanceTransaction;
use SolidInvoice\LicensingBundle\Exception\LicensingException;
use SolidInvoice\UserBundle\DTO\ChangePassword;
use SolidInvoice\UserBundle\Entity\User;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use function array_column;
use function array_find;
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
        private UserPasswordHasherInterface $passwordHasher,
        private ValidatorInterface $validator,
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
     * For somebody who lost their phone: the code is switched off, and they may set up a new one. Devices they trusted
     * before have to give a code again too.
     */
    public function resetSecondStep(string $membershipId, Actor $by): void
    {
        $this->transaction->run(function () use ($membershipId, $by): void {
            $member = array_find($this->members(), static fn (CompanyUser $member): bool => $member->getId()->toBase58() === $membershipId);

            if (! $member instanceof CompanyUser) {
                throw LicensingException::because('That person is not a member of this company.');
            }

            $user = $member->getUser();

            if ($user->getId()->toBase58() === $by->id) {
                throw LicensingException::because('Another administrator has to do this for you. To move to a new phone, disable the authenticator app in your profile and set it up again.');
            }

            // The platform keeps the version of trusted devices to itself, hence a query.
            $this->entityManager->createQuery('UPDATE ' . User::class . ' u SET u.totpSecret = NULL, u.emailAuthEnabled = false, u.authCode = NULL, u.backupCodes = NULL, u.trustedVersion = u.trustedVersion + 1 WHERE u.id = :id')
                ->setParameter('id', $user->getId(), UlidType::NAME)
                ->execute();
            $this->audit->record('staff.phone_code_reset', 'User', $user->getId()->toBase58(), $by, ['member' => (string) $user->getEmail()]);
        });
    }

    /**
     * For somebody who forgot their password: an administrator gives them a new one. They are signed out
     * wherever they were, because the password they signed in with is gone.
     */
    public function setPassword(string $membershipId, #[SensitiveParameter] string $password, Actor $by): void
    {
        $this->transaction->run(function () use ($membershipId, $password, $by): void {
            $member = array_find($this->members(), static fn (CompanyUser $member): bool => $member->getId()->toBase58() === $membershipId);

            if (! $member instanceof CompanyUser) {
                throw LicensingException::because('That person is not a member of this company.');
            }

            $user = $member->getUser();

            if ($user->getId()->toBase58() === $by->id) {
                throw LicensingException::because('Change your own password from your profile.');
            }

            // Whoever also works for another company signs in there with the same password.
            if ($this->entityManager->getRepository(CompanyUser::class)->count(['user' => $user->getId()]) > 1) {
                throw LicensingException::because('That person also belongs to another company, so their password cannot be set here.');
            }

            // The same rules as for somebody choosing their own.
            $violations = $this->validator->validatePropertyValue(ChangePassword::class, 'plainPassword', $password);

            if (\count($violations) > 0) {
                throw LicensingException::because((string) $violations->get(0)->getMessage());
            }

            $user->setPassword($this->passwordHasher->hashPassword($user, $password));
            $this->entityManager->flush();
            $this->audit->record('staff.password_set', 'User', $user->getId()->toBase58(), $by, ['member' => (string) $user->getEmail()]);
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
