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

namespace SolidInvoice\CoreBundle\Branding;

use function base64_encode;
use function file_get_contents;

/**
 * The ZAMCOPS logo. Handed out as base64 so that it also shows in emails and PDFs.
 */
enum BrandImage: string
{
    case Logo = 'logo.png';
    // As the office prints it on its invoices and receipts
    case DocumentLogo = 'document-logo.png';
    // Printed faintly behind the wording of every document
    case Watermark = 'watermark.jpg';

    /** The disc and streamers alone, for places too small for the name. */
    case Icon = 'icon.png';

    public function base64(): string
    {
        return base64_encode((string) file_get_contents(__DIR__ . '/../Resources/branding/' . $this->value));
    }
}
