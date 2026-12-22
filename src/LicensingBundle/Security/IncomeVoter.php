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

namespace SolidInvoice\LicensingBundle\Security;

use Override;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use function array_any;

/**
 * Who may see the income report.
 *
 * @extends Voter<string, mixed>
 */
final class IncomeVoter extends Voter
{
    public const string VIEW = 'VIEW_INCOME';

    private const array ROLES = [StaffRole::Administrator, StaffRole::GeneralManager, StaffRole::ChiefLicensingOfficer, StaffRole::Finance];

    public function __construct(
        private readonly AccessDecisionManagerInterface $decisions,
    ) {
    }

    #[Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::VIEW === $attribute;
    }

    #[Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        return array_any(self::ROLES, fn (StaffRole $role): bool => $this->decisions->decide($token, [$role->value]));
    }
}
