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

use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\UserBundle\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use function trim;

/**
 * The signed-in member of staff, as recorded on what they do and printed on what they issue.
 */
final readonly class CurrentActor
{
    public function __construct(
        private Security $security,
    ) {
    }

    public function get(): Actor
    {
        $user = $this->security->getUser();

        if (! $user instanceof User) {
            throw new AccessDeniedException();
        }

        $name = trim($user->getFirstName() . ' ' . $user->getLastName());

        return new Actor($user->getId()->toBase58(), '' === $name ? $user->getUserIdentifier() : $name);
    }
}
