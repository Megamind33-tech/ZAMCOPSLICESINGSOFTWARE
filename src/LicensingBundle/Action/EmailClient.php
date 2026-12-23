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

use SolidInvoice\LicensingBundle\Service\ClientMail;
use SolidInvoice\LicensingBundle\Service\ClientPapers;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use function preg_match;

/**
 * Sends the client an invoice, receipt, licence or statement (again).
 */
final class EmailClient extends AbstractController
{
    public function __construct(
        private readonly ClientPapers $papers,
        private readonly ClientMail $clientMail,
    ) {
    }

    public function __invoke(Request $request, string $kind, string $id): RedirectResponse
    {
        $subject = $this->papers->find($kind, $id, $request->query->getString('from'), $request->query->getString('until'));

        if (null === $subject) {
            throw $this->createNotFoundException();
        }

        if ($this->isCsrfTokenValid('email_client', $request->request->getString('_token'))) {
            $this->clientMail->queue($subject);
            $this->addFlash('success', 'client_mail.queued');
        } else {
            $this->addFlash('error', 'licence.flash.invalid_csrf');
        }

        $back = $request->request->getString('back');

        // Only ever back to a page of this system
        return $this->redirect(1 === preg_match('#^/licensing/[A-Za-z0-9/_-]+$#', $back) ? $back : $this->generateUrl('_licensing_applications'));
    }
}
