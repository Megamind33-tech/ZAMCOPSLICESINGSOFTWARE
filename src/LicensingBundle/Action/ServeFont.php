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

namespace SolidInvoice\LicensingBundle\Action;

use SolidInvoice\LicensingBundle\Design\Fonts;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Gives the designer the same font files that the PDF is made with.
 */
final class ServeFont
{
    public function __invoke(string $file): BinaryFileResponse
    {
        $path = Fonts::path($file) ?? throw new NotFoundHttpException();

        return new BinaryFileResponse($path, headers: ['Content-Type' => 'font/ttf'])->setMaxAge(604_800);
    }
}
