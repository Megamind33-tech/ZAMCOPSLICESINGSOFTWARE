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
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\CoreBundle\Repository\CompanyRepository;
use SolidWorx\Platform\PlatformBundle\Security\Voter\TenantCreationVoter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Refuses a second company. The platform asks this for the page as well as for every link to it.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\SingleOfficeTest
 *
 * @extends Voter<string, mixed>
 */
final class SingleOfficeVoter extends Voter
{
    public function __construct(
        private readonly CompanyRepository $companyRepository,
        #[Autowire(env: 'bool:SOLIDINVOICE_SINGLE_OFFICE')]
        private readonly bool $singleOffice,
    ) {
    }

    #[Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return $this->singleOffice && $attribute === TenantCreationVoter::TENANT_CREATE;
    }

    #[Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        if (! $this->companyRepository->findOneBy([]) instanceof Company) {
            return true;
        }

        $vote?->addReason('This system is for one office only.');

        return false;
    }
}
