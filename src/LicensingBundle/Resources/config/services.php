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

use SolidInvoice\DashboardBundle\Checklist\ChecklistItemInterface;
use SolidInvoice\LicensingBundle\SolidInvoiceLicensingBundle;
use SolidInvoice\LicensingBundle\Widget\LicensingWorkWidget;
use SolidInvoice\LicensingBundle\Widget\OwnClientsWidget;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $containerConfigurator): void {
    $services = $containerConfigurator->services();

    $services
        ->defaults()
        ->autoconfigure()
        ->autowire()
        ->public()
        ->bind('$invoiceStateMachine', service('state_machine.invoice'))
        ->bind('$cacheDir', param('kernel.cache_dir'));

    $services
        ->instanceof(ChecklistItemInterface::class)
        ->tag('dashboard.checklist_item');

    $services
        ->load(SolidInvoiceLicensingBundle::NAMESPACE . '\\', dirname(__DIR__, 2))
        ->exclude(dirname(__DIR__, 2) . '/{Action/Concerns,DependencyInjection,Design,Email,Entity,Enum,Exception,Message/{ConfirmProvenPayment,IssueLicence,LicensePaidInvoice,ReprintLicence,SendToClient}.php,Model,Resources,Tariff/{FeeCalculation,FeeSheet,Question,QuestionKind,Tariff}.php,Tests}');

    // Above the invoice figures, below the setup checklist
    $services
        ->set(LicensingWorkWidget::class)
        ->tag('dashboard.widget', ['priority' => 250, 'location' => 'top']);

    $services
        ->set(OwnClientsWidget::class)
        ->tag('dashboard.widget', ['priority' => 240, 'location' => 'top']);
};
