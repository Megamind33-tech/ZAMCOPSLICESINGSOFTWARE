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

namespace SolidInvoice\CoreBundle\Security;

use Doctrine\ORM\EntityManagerInterface;
use Override;
use SensitiveParameter;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\CompanyUser;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\UserBundle\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Uid\Ulid;

/**
 * Whether the user holds a staff role in the current company. Read from the database each time
 * rather than from the session, so taking a role away works at once.
 *
 * @extends Voter<string, mixed>
 */
final class StaffRoleVoter extends Voter
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CompanySelector $companySelector,
    ) {
    }

    #[Override]
    public function supportsAttribute(string $attribute): bool
    {
        return StaffRole::tryFrom($attribute) instanceof StaffRole;
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $this->supportsAttribute($attribute);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, #[SensitiveParameter] TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        $company = $this->companySelector->getCompany();

        if (! $user instanceof User || ! $company instanceof Ulid) {
            return false;
        }

        $membership = $this->entityManager->getRepository(CompanyUser::class)->findOneBy(['user' => $user->getId(), 'tenant' => $company]);

        return $membership instanceof CompanyUser && $membership->hasStaffRole(StaffRole::from($attribute));
    }
}
