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

use SolidInvoice\FinanceBundle\SolidInvoiceFinanceBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $containerConfigurator): void {
    $services = $containerConfigurator->services();

    $services
        ->defaults()
        ->autoconfigure()
        ->autowire()
        ->public()
        ->bind('$invoiceStateMachine', service('state_machine.invoice'));

    $services
        ->load(SolidInvoiceFinanceBundle::NAMESPACE . '\\', dirname(__DIR__, 2))
        ->exclude(dirname(__DIR__, 2) . '/{DependencyInjection,Entity,Enum,Event,Exception,Message/SendServiceCharges.php,Lenco/{LencoCollection,LencoException,LencoRefusal,LencoTransfer}.php,Resources,Tests,Service/Actor.php}');
};
