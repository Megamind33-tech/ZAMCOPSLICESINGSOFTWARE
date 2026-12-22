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

namespace SolidInvoice\CoreBundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Lets templates/platform replace single templates of the platform's "Ui" namespace, which it
 * registers ahead of anything the application configures.
 */
final class PlatformTemplatesPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $container->getDefinition('twig.loader.native_filesystem')
            ->addMethodCall('prependPath', ['%kernel.project_dir%/templates/platform', 'Ui']);
    }
}
