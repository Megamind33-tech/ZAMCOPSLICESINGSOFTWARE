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

use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\CoreBundle\Response\PdfResponse;
use SolidInvoice\LicensingBundle\Entity\IssuedDocument;
use SolidInvoice\LicensingBundle\Service\DocumentLink;
use SolidInvoice\LicensingBundle\Service\DocumentStorage;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Ulid;
use Twig\Environment;
use Twig\Error\Error;

/**
 * The PDF of a receipt or licence, for the client who was sent a link to it.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\ClientWhatsAppTest
 */
final readonly class OpenDocument
{
    private const array HEADERS = [
        'Cache-Control' => 'no-store, private',
        'X-Robots-Tag' => 'noindex, nofollow',
        'Referrer-Policy' => 'no-referrer',
    ];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private TenantManager $tenantManager,
        private DocumentLink $link,
        private DocumentStorage $storage,
        private Environment $twig,
    ) {
    }

    /**
     * @throws Error
     */
    public function __invoke(Request $request, string $id): Response
    {
        // The client is not signed in, so no company is selected. The signature says which document may be opened.
        $document = $this->link->isValid($request) && Ulid::isValid($id, Ulid::FORMAT_BASE_58)
            ? $this->tenantManager->runWithoutFilter(fn (): ?IssuedDocument => $this->entityManager->getRepository(IssuedDocument::class)->find(Ulid::fromString($id)))
            : null;

        if (! $document instanceof IssuedDocument) {
            return new Response($this->twig->render('@SolidInvoiceLicensing/document_link_expired.html.twig'), Response::HTTP_FORBIDDEN, self::HEADERS);
        }

        return new PdfResponse($this->storage->read($document), $document->getNumber() . '.pdf', headers: self::HEADERS);
    }
}
