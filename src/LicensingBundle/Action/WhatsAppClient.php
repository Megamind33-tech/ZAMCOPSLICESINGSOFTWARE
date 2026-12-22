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
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\LicensingBundle\Entity\IssuedDocument;
use SolidInvoice\LicensingBundle\Message\SendToClient;
use SolidInvoice\LicensingBundle\Service\ClientWhatsApp;
use SolidInvoice\LicensingBundle\Service\CurrentActor;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Opens a prepared WhatsApp message to the client, in a tab of its own.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\ClientWhatsAppTest
 */
final class WhatsAppClient extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClientWhatsApp $whatsApp,
        private readonly CurrentActor $actor,
    ) {
    }

    public function __invoke(Request $request, string $kind, string $id): RedirectResponse
    {
        $subject = $this->entityManager->getRepository(SendToClient::INVOICE === $kind ? Invoice::class : IssuedDocument::class)->find($id);

        if ((! $subject instanceof Invoice && ! $subject instanceof IssuedDocument) || ($subject instanceof Invoice && InvoiceStatus::Draft === $subject->getStatus())) {
            throw $this->createNotFoundException();
        }

        if (! $this->isCsrfTokenValid('whatsapp_client', $request->request->getString('_token'))) {
            $this->addFlash('error', 'licence.flash.invalid_csrf');

            return $this->redirectToRoute('_licensing_applications');
        }

        $url = $this->whatsApp->open($subject, $request->request->getString('to'), $this->actor->get());

        if (null === $url) {
            $this->addFlash('error', 'whatsapp.not_a_number');

            return $this->redirectToRoute('_licensing_applications');
        }

        return new RedirectResponse($url);
    }
}
