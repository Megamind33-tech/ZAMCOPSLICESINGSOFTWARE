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

use SolidInvoice\LicensingBundle\Service\ShopSheet;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use function sys_get_temp_dir;

/**
 * The empty Excel file for the shops of a chain.
 */
final class ShopTemplate extends AbstractController
{
    public function __construct(
        private readonly ShopSheet $sheet,
    ) {
    }

    public function __invoke(): BinaryFileResponse
    {
        $path = new Filesystem()->tempnam(sys_get_temp_dir(), 'shops', '.xlsx');
        $this->sheet->writeTemplate($path);

        return $this->file($path, 'shops.xlsx', ResponseHeaderBag::DISPOSITION_ATTACHMENT)->deleteFileAfterSend();
    }
}
