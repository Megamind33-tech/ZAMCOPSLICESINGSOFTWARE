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

namespace SolidInvoice\CoreBundle\Twig\Extension;

use Override;
use SolidInvoice\CoreBundle\Feature\OfficeFeatures;
use SolidInvoice\SaasBundle\Feature\Feature;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `office_uses('quotes')`: false hides the feature completely, where a disabled feature gate only offers an upgrade.
 */
final class OfficeFeatureExtension extends AbstractExtension
{
    public function __construct(
        private readonly OfficeFeatures $officeFeatures,
    ) {
    }

    /**
     * @return list<TwigFunction>
     */
    #[Override]
    public function getFunctions(): array
    {
        return [
            new TwigFunction('office_uses', fn (string $feature): bool => $this->officeFeatures->uses(Feature::from($feature))),
        ];
    }
}
