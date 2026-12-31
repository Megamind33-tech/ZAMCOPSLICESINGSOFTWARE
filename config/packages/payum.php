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

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Entity\PaymentMethod;
use SolidInvoice\PaymentBundle\Entity\SecurityToken;
use SolidInvoice\PaymentBundle\Form\Methods\Lenco;

return App::config([
    'parameters' => [
        'payum.template.layout' => '@SolidInvoicePayment/layout.html.twig',
    ],
    'payum' => [
        'security' => [
            'token_storage' => [
                SecurityToken::class => [
                    'doctrine' => 'orm',
                ],
            ],
        ],
        'storages' => [
            Payment::class => [
                'doctrine' => 'orm',
            ],
        ],
        'dynamic_gateways' => [
            'sonata_admin' => false,
            'config_storage' => [
                PaymentMethod::class => [
                    'doctrine' => 'orm',
                ],
            ],
            'encryption' => [
                'defuse_secret_key' => env('SOLIDINVOICE_APP_SECRET')
            ],
        ],
    ],
    'payment' => [
        'gateways' => [
            ['name' => 'credit', 'factory' => 'offline'],
            ['name' => 'custom', 'factory' => 'offline'],
            ['name' => 'cash', 'factory' => 'offline'],
            ['name' => 'bank_transfer', 'factory' => 'offline'],
            ['name' => 'cheque', 'factory' => 'offline'],
            ['name' => 'card_terminal', 'factory' => 'offline'],
            ['name' => 'mobile_money', 'factory' => 'offline'],
            ['name' => 'lenco', 'factory' => 'lenco', 'form' => Lenco::class],
        ],
    ],
]);
