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
use SolidInvoice\LicensingBundle\Message\SendToClient;
use SolidInvoice\LicensingBundle\Model\Statement;
use SolidInvoice\LicensingBundle\Report\ClientAccount;
use SolidInvoice\LicensingBundle\Service\ClientPapers;
use SolidInvoice\LicensingBundle\Service\DocumentLink;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;
use Twig\Error\Error;

/**
 * The PDF of a statement, for the client who was sent a link to it.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\ClientStatementTest
 */
final readonly class OpenStatement
{
    public function __construct(
        private TenantManager $tenantManager,
        private DocumentLink $link,
        private ClientPapers $papers,
        private ClientAccount $account,
        private Environment $twig,
    ) {
    }

    /**
     * @throws Error
     */
    public function __invoke(Request $request, string $id, string $from, string $until): Response
    {
        // The client is not signed in, so no company is selected. The signature says which statement may be opened.
        $statement = $this->link->isValid($request)
            ? $this->tenantManager->runWithoutFilter(fn () => $this->papers->find(SendToClient::STATEMENT, $id, $from, $until))
            : null;

        if (! $statement instanceof Statement) {
            return new Response($this->twig->render('@SolidInvoiceLicensing/document_link_expired.html.twig'), Response::HTTP_FORBIDDEN, OpenDocument::HEADERS);
        }

        return $this->tenantManager->runAs($statement->getCompany(), fn (): Response => new PdfResponse($this->account->pdf($statement), $this->account->fileName($statement), headers: OpenDocument::HEADERS));
    }
}
