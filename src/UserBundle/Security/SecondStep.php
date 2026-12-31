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

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The code from a phone app that staff may enter after their password. Nobody has to: whoever switches it on is
 * asked for it from then on. Codes by email are not offered in this office: a password is reset through that
 * same mailbox, so they would not be a second step.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\SecondStepTest
 */
final readonly class SecondStep
{
    public function __construct(
        #[Autowire(env: 'bool:SOLIDINVOICE_SINGLE_OFFICE')]
        private bool $singleOffice,
    ) {
    }

    public function offersEmail(): bool
    {
        return ! $this->singleOffice;
    }
}
