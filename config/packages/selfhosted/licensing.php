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

use SolidInvoice\CoreBundle\Feature\OfficeFeatureGate;
use SolidInvoice\CoreBundle\Feature\UnlicensedBrandingFeatureGate;
use SolidInvoice\CoreBundle\Licensing\CompanySubjectResolver;
use SolidWorx\Platform\LicensingBundle\SubjectResolver;
use SolidWorx\Platform\PlatformBundle\Feature\FeatureGate;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $containerConfigurator): void {
    $services = $containerConfigurator->services();

    // The platform reads this alias to bind products that are scoped to a company.
    $services->set(CompanySubjectResolver::class)->autowire();
    $services->alias(SubjectResolver::class, CompanySubjectResolver::class);

    // Branding is removable only with a license: sits inside LicensedFeatureGate (decoration priority 0;
    // a higher priority is applied first, i.e. closer to the original) so it answers only what that gate
    // does not map.
    $services
        ->set(UnlicensedBrandingFeatureGate::class)
        ->decorate(FeatureGate::class, priority: 10)
        ->arg('$inner', service('.inner'));

    // Products, quotes and recurring invoices are off in a single office.
    $services
        ->set(OfficeFeatureGate::class)
        ->autowire()
        ->decorate(FeatureGate::class, priority: 20)
        ->arg('$inner', service('.inner'));
};
