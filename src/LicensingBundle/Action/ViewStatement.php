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
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a client was invoiced, paid and still owes: on the screen, as a PDF, and from there to the client.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\ClientStatementTest
 */
final class ViewStatement extends AbstractController
{
    public function __construct(
        private readonly ClientPapers $papers,
        private readonly ClientAccount $account,
    ) {
    }

    public function __invoke(Request $request, string $id, ?string $from = null, ?string $until = null, string $format = 'html'): Response
    {
        // What the dates on the page send
        $hasChosen = $request->query->has('from') || $request->query->has('until');
        $statement = $hasChosen
            ? $this->papers->find(SendToClient::STATEMENT, $id, $request->query->getString('from'), $request->query->getString('until'))
            : $this->papers->find(SendToClient::STATEMENT, $id, $from, $until);

        if (! $statement instanceof Statement) {
            throw $this->createNotFoundException();
        }

        // The address always says which days are shown, so a statement sent from here is the one on the screen.
        if ($hasChosen || $statement->period() !== ['from' => $from, 'until' => $until]) {
            return $this->redirectToRoute('_licensing_statement', ['id' => $statement->getId()?->toBase58(), 'format' => $format] + $statement->period());
        }

        if ('pdf' === $format) {
            return new PdfResponse($this->account->pdf($statement), $this->account->fileName($statement), headers: ['Cache-Control' => 'no-store, private']);
        }

        return $this->render('@SolidInvoiceLicensing/statement.html.twig', [
            'statement' => $statement,
            'accounts' => $this->account->accounts($statement),
            'agrees' => $this->account->agrees($statement->getClient()),
        ]);
    }
}
