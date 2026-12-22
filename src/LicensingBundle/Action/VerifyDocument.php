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

use SolidInvoice\LicensingBundle\Service\DocumentVerifier;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;
use Twig\Error\Error;
use function trim;

/**
 * Public page behind the QR code on licences and receipts.
 */
final readonly class VerifyDocument
{
    public function __construct(
        private DocumentVerifier $verifier,
        private Environment $twig,
    ) {
    }

    /**
     * @throws Error
     */
    public function __invoke(Request $request, string $code = ''): Response
    {
        $code = trim('' === $code ? $request->query->getString('code') : $code);
        $result = '' === $code ? null : $this->verifier->verify($code);

        $response = new Response(
            $this->twig->render('@SolidInvoiceLicensing/verify.html.twig', ['code' => $code, 'result' => $result]),
            '' !== $code && null === $result ? Response::HTTP_NOT_FOUND : Response::HTTP_OK,
        );

        // A revocation must show at once, and the holder's details do not belong in search results.
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
