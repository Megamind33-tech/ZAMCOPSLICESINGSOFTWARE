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

namespace SolidInvoice\UserBundle\Security;

use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\CoreBundle\Entity\CompanyUser;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\UserBundle\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use function array_any;

/**
 * The code from a phone app that staff enter after their password. In this office whoever holds one of the
 * roles below has to use it; everybody else may. Codes by email are not offered here: a password is reset
 * through that same mailbox, so they would not be a second step.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\SecondStepTest
 */
final readonly class SecondStep
{
    public const array REQUIRED_FOR = [StaffRole::Administrator, StaffRole::ChiefLicensingOfficer, StaffRole::Approver, StaffRole::Finance];

    public function __construct(
        private Security $security,
        private EntityManagerInterface $entityManager,
        #[Autowire(env: 'bool:SOLIDINVOICE_SINGLE_OFFICE')]
        private bool $singleOffice,
    ) {
    }

    public function offersEmail(): bool
    {
        return ! $this->singleOffice;
    }

    public function isRequired(): bool
    {
        $user = $this->security->getUser();

        if (! $this->singleOffice || ! $user instanceof User) {
            return false;
        }

        // Not the role voter: that one says no until a company is chosen, which is later in the first request.
        $memberships = $this->entityManager->getRepository(CompanyUser::class)->findBy(['user' => $user->getId()]);

        return array_any($memberships, static fn (CompanyUser $membership): bool => array_any(self::REQUIRED_FOR, $membership->hasStaffRole(...)));
    }

    /**
     * Whether the person signed in still has to set it up before anything else.
     */
    public function isMissing(): bool
    {
        $user = $this->security->getUser();

        return $user instanceof User && ! $user->isTotpAuthenticationEnabled() && $this->isRequired();
    }
}
