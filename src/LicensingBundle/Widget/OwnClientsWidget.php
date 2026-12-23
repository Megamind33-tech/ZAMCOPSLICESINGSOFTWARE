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

namespace SolidInvoice\LicensingBundle\Widget;

use SolidInvoice\CoreBundle\Security\OwnClients;
use SolidInvoice\DashboardBundle\Widgets\WidgetInterface;
use SolidInvoice\LicensingBundle\Report\OfficerCollections;
use SolidInvoice\UserBundle\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * An officer's own clients and collections, where management sees the totals of the office.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\OwnClientsTest
 */
final readonly class OwnClientsWidget implements WidgetInterface
{
    public function __construct(
        private Security $security,
        private OwnClients $ownClients,
        private OfficerCollections $collections,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function getData(): array
    {
        $user = $this->security->getUser();

        return ['group' => $user instanceof User && ! $this->ownClients->seesAll($user) ? $this->collections->of($user->getId()) : null];
    }

    public function getTemplate(): string
    {
        return '@SolidInvoiceLicensing/own_clients_widget.html.twig';
    }
}
