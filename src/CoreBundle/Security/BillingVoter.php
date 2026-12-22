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

use Override;
use SensitiveParameter;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Who may create and change invoices, record payments, and delete clients (which deletes their
 * invoices). In this office only Finance; everyone on the staff can see them.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\BillingAccessTest
 *
 * @extends Voter<string, mixed>
 */
final class BillingVoter extends Voter
{
    public const string MANAGE = 'MANAGE_BILLING';

    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
        #[Autowire(env: 'bool:SOLIDINVOICE_SINGLE_OFFICE')]
        private readonly bool $singleOffice,
    ) {
    }

    #[Override]
    public function supportsAttribute(string $attribute): bool
    {
        return self::MANAGE === $attribute;
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $this->supportsAttribute($attribute);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, #[SensitiveParameter] TokenInterface $token, ?Vote $vote = null): bool
    {
        return ! $this->singleOffice || $this->accessDecisionManager->decide($token, [StaffRole::Finance->value]);
    }
}
