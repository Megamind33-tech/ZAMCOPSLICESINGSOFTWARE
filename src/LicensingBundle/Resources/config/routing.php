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

use SolidInvoice\LicensingBundle\Action\DownloadDocument;
use SolidInvoice\LicensingBundle\Action\VerifyDocument;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

return static function (RoutingConfigurator $routingConfigurator): void {
    $routingConfigurator
        ->add('_document_verify', '/verify/document/{code}')
        ->controller(VerifyDocument::class)
        ->defaults(['code' => ''])
        ->methods([Request::METHOD_GET]);

    $routingConfigurator
        ->add('_document_download', '/licensing/documents/{id}')
        ->controller(DownloadDocument::class)
        ->methods([Request::METHOD_GET]);
};
