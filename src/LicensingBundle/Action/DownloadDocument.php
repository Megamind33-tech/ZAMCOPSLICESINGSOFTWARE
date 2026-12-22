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

use SolidInvoice\CoreBundle\Response\PdfResponse;
use SolidInvoice\LicensingBundle\Entity\IssuedDocument;
use SolidInvoice\LicensingBundle\Service\DocumentStorage;

/**
 * Staff access to an issued PDF. The tenant filter limits it to documents of the current company.
 */
final readonly class DownloadDocument
{
    public function __construct(
        private DocumentStorage $storage,
    ) {
    }

    public function __invoke(IssuedDocument $document): PdfResponse
    {
        return new PdfResponse($this->storage->read($document), $document->getNumber() . '.pdf', headers: ['Cache-Control' => 'no-store, private']);
    }
}
