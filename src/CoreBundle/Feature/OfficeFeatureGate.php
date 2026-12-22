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

namespace SolidInvoice\CoreBundle\Feature;

use Override;
use SolidInvoice\SaasBundle\Feature\Feature;
use SolidWorx\Platform\PlatformBundle\Feature\FeatureGate;
use SolidWorx\Platform\PlatformBundle\Feature\FeatureType;
use SolidWorx\Platform\PlatformBundle\Feature\FeatureValue;
use SolidWorx\Platform\PlatformBundle\Feature\SubscribableInterface;
use SolidWorx\Platform\PlatformBundle\Feature\UpgradeOptions;

/**
 * Self-hosted only: registered from config/packages/selfhosted/licensing.php, inside LicensedFeatureGate.
 *
 * Answers "no" for the features in {@see OfficeFeatures}.
 */
final readonly class OfficeFeatureGate implements FeatureGate
{
    public function __construct(
        private FeatureGate $inner,
        private OfficeFeatures $officeFeatures,
    ) {
    }

    #[Override]
    public function resolve(string $featureKey, ?SubscribableInterface $for = null): FeatureValue
    {
        return $this->uses($featureKey)
            ? $this->inner->resolve($featureKey, $for)
            : new FeatureValue($featureKey, FeatureType::BOOLEAN, false);
    }

    #[Override]
    public function isEnabled(string $featureKey, ?SubscribableInterface $for = null): bool
    {
        return $this->uses($featureKey) && $this->inner->isEnabled($featureKey, $for);
    }

    #[Override]
    public function canUse(string $featureKey, int $currentUsage = 0, ?SubscribableInterface $for = null): bool
    {
        return $this->uses($featureKey) && $this->inner->canUse($featureKey, $currentUsage, $for);
    }

    #[Override]
    public function remaining(string $featureKey, int $currentUsage = 0, ?SubscribableInterface $for = null): ?int
    {
        return $this->uses($featureKey) ? $this->inner->remaining($featureKey, $currentUsage, $for) : null;
    }

    #[Override]
    public function upgradeOptions(string $featureKey): UpgradeOptions
    {
        return $this->uses($featureKey) ? $this->inner->upgradeOptions($featureKey) : new UpgradeOptions([]);
    }

    private function uses(string $featureKey): bool
    {
        $feature = Feature::tryFrom($featureKey);

        return ! $feature instanceof Feature || $this->officeFeatures->uses($feature);
    }
}
