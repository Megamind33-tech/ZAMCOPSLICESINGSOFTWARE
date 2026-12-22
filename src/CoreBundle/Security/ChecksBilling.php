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

use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * For the lists that offer to change invoices or payments.
 *
 * @see BillingVoter
 */
trait ChecksBilling
{
    private AuthorizationCheckerInterface $authorizationChecker;

    #[Required]
    public function setAuthorizationChecker(
        AuthorizationCheckerInterface $authorizationChecker
    ): void {
        $this->authorizationChecker = $authorizationChecker;
    }

    protected function canManageBilling(): bool
    {
        return $this->authorizationChecker->isGranted(BillingVoter::MANAGE);
    }
}
