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

namespace SolidInvoice\LicensingBundle\Action;

use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\LicensingBundle\Service\CurrentActor;
use SolidInvoice\LicensingBundle\Service\LicenceTypeEditor;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use function is_numeric;
use function round;

/**
 * Moves every tariff with the consumer price index.
 */
#[IsGranted(StaffRole::ChiefLicensingOfficer->value)]
final class SetPriceIndex extends AbstractController
{
    public function __construct(
        private readonly LicenceTypeEditor $editor,
        private readonly CurrentActor $actor,
    ) {
    }

    public function __invoke(Request $request): RedirectResponse
    {
        $index = $request->request->getString('index');

        if (! $this->isCsrfTokenValid('licence_price_index', $request->request->getString('_token'))) {
            $this->addFlash('error', 'licence.flash.invalid_csrf');
        } elseif (! is_numeric($index) || (float) $index < 1 || (float) $index > 1000) {
            $this->addFlash('error', 'licence.price_index.invalid');
        } else {
            $this->editor->setPriceIndex((int) round((float) $index * 100), $this->actor->get());
            $this->addFlash('success', 'licence.flash.type_saved');
        }

        return $this->redirectToRoute('_licensing_types');
    }
}
