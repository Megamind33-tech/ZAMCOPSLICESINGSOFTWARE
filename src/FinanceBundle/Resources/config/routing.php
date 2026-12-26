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

use SolidInvoice\FinanceBundle\Action\LencoWebhook;
use SolidInvoice\FinanceBundle\Action\MobileMoneyStatus;
use SolidInvoice\FinanceBundle\Action\PayByCard;
use SolidInvoice\FinanceBundle\Action\PayByMobileMoney;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

return static function (RoutingConfigurator $routingConfigurator): void {
    $routingConfigurator
        ->add('_mobile_money_pay', '/pay/{uuid}')
        ->controller(PayByMobileMoney::class)
        ->methods([Request::METHOD_GET, Request::METHOD_POST]);

    $routingConfigurator
        ->add('_mobile_money_status', '/pay/status/{reference}')
        ->controller(MobileMoneyStatus::class)
        ->methods([Request::METHOD_GET]);

    $routingConfigurator
        ->add('_card_payment', '/pay/card/{reference}')
        ->controller(PayByCard::class)
        ->methods([Request::METHOD_GET]);

    $routingConfigurator
        ->add('_lenco_webhook', '/lenco/webhook')
        ->controller(LencoWebhook::class)
        ->methods([Request::METHOD_POST]);
};
