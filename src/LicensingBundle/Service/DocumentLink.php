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

namespace SolidInvoice\LicensingBundle\Service;

use DateInterval;
use SolidInvoice\LicensingBundle\Entity\IssuedDocument;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use function http_build_query;
use function sprintf;
use function strlen;
use function substr;

/**
 * A link with which a client can open their own receipt or licence without signing in. It is
 * signed and expires. The verification code printed on a document never opens the PDF.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\ClientWhatsAppTest
 */
final readonly class DocumentLink
{
    public const int DAYS = 30;

    public function __construct(
        private UriSigner $signer,
        private UrlGeneratorInterface $router,
    ) {
    }

    public function to(IssuedDocument $document): string
    {
        // Only the path is signed, so a proxy that changes the scheme or host does not break the link.
        $path = $this->router->generate('_document_open', ['id' => $document->getId()?->toBase58()]);
        $signed = $this->signer->sign($path, new DateInterval(sprintf('P%dD', self::DAYS)));

        return $this->router->generate('_document_open', ['id' => $document->getId()?->toBase58()], UrlGeneratorInterface::ABSOLUTE_URL) . substr($signed, strlen($path));
    }

    public function isValid(Request $request): bool
    {
        // Anything a messaging app adds to the address is left out of the check.
        return $this->signer->check($request->getBaseUrl() . $request->getPathInfo() . '?' . http_build_query([
            '_expiration' => $request->query->getString('_expiration'),
            '_hash' => $request->query->getString('_hash'),
        ]));
    }
}
