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

namespace SolidInvoice\LicensingBundle\Action\Concerns;

use SolidInvoice\FinanceBundle\Exception\FinanceException;
use SolidInvoice\LicensingBundle\Exception\LicensingException;
use Symfony\Contracts\Service\Attribute\Required;
use Symfony\Contracts\Translation\TranslatorInterface;

trait ReportsRefusals
{
    private TranslatorInterface $translator;

    #[Required]
    public function setTranslator(
        TranslatorInterface $translator
    ): void {
        $this->translator = $translator;
    }

    /**
     * Runs a step, and tells the user why when a licensing or finance rule refuses it.
     *
     * @param callable(): mixed $operation
     */
    private function attempt(callable $operation, ?string $success = null): bool
    {
        try {
            $operation();
        } catch (LicensingException | FinanceException $e) {
            $this->addFlash('error', $this->translator->trans('licence.flash.refused', ['%reason%' => $e->getMessage()]));

            return false;
        }

        if (null !== $success) {
            $this->addFlash('success', $success);
        }

        return true;
    }
}
