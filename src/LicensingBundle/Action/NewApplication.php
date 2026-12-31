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

use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Repository\ClientRepository;
use SolidInvoice\LicensingBundle\Action\Concerns\BillsApplications;
use SolidInvoice\LicensingBundle\Action\Concerns\ReportsRefusals;
use SolidInvoice\LicensingBundle\Entity\Licence;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidInvoice\LicensingBundle\Form\Type\ApplicationType;
use SolidInvoice\LicensingBundle\Message\SendToClient;
use SolidInvoice\LicensingBundle\Model\Estimate;
use SolidInvoice\LicensingBundle\Repository\AssessmentRepository;
use SolidInvoice\LicensingBundle\Repository\LicenceRepository;
use SolidInvoice\LicensingBundle\Service\ClientPapers;
use SolidInvoice\LicensingBundle\Service\CurrentActor;
use SolidInvoice\LicensingBundle\Service\LicensingWorkflow;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Ulid;
use function array_diff_key;

/**
 * Records an application and sends the client its invoice at once, or only an estimate. With `?renews=` it renews that licence.
 */
final class NewApplication extends AbstractController
{
    use BillsApplications;
    use ReportsRefusals;

    public function __construct(
        private readonly LicensingWorkflow $workflow,
        private readonly LicenceRepository $licences,
        private readonly AssessmentRepository $assessments,
        private readonly ClientRepository $clients,
        private readonly CurrentActor $actor,
        private readonly ClientPapers $papers,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $renews = $this->renews($request);
        $form = $this->createForm(ApplicationType::class, ['client' => $this->chosen($request), 'answers' => $this->lastAnswers($renews)], ['licence_type' => $renews?->getLicenceType()]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{client?: Client, type?: LicenceType, answers?: array<string, mixed>} $data */
            $data = $form->getData();
            $client = $renews?->getClient() ?? $data['client'] ?? null;
            $type = $renews?->getLicenceType() ?? $data['type'] ?? null;
            \assert($client instanceof Client && $type instanceof LicenceType);
            $application = null;

            $estimate = $request->request->has('estimate');

            if ($this->attempt(function () use (&$application, $client, $type, $data, $renews, $estimate): void {
                $application = $this->workflow->apply($client, $type, $data['answers'] ?? [], $this->actor->get(), $renews);

                if ($estimate) {
                    $this->workflow->submit($application, $this->actor->get());
                } else {
                    $this->workflow->bill($application, $this->actor->get());
                }
            }) && $application instanceof LicenceApplication) {
                if ($estimate) {
                    $this->sendEstimate($application);
                } else {
                    $this->sayWhereTheInvoiceWent($application);
                }

                return $this->redirectToRoute('_licensing_application_view', ['id' => $application->getId()?->toBase58()]);
            }
        }

        return $this->render('@SolidInvoiceLicensing/application_new.html.twig', ['form' => $form, 'renews' => $renews]);
    }

    private function sendEstimate(LicenceApplication $application): void
    {
        $estimate = $this->papers->find(SendToClient::ESTIMATE, (string) $application->getId());
        \assert($estimate instanceof Estimate);
        $this->clientMail->queue($estimate);
        $this->addFlash('success', $this->clientMail->canEmail($estimate) ? 'licence.flash.estimated' : 'licence.flash.estimated_no_email');
    }

    /**
     * What was last confirmed about the premises, to start a renewal from.
     *
     * @return array<string, bool|int|string>
     */
    private function lastAnswers(?Licence $licence): array
    {
        $assessment = $licence instanceof Licence ? $this->assessments->findOneBy(['application' => $licence->getApplication()]) : null;

        // Whether music is used without a licence has to be asked again.
        return array_diff_key($assessment?->getAnswers() ?? [], ['music_started' => true, 'new_registration' => true, 'discount' => true]);
    }

    /** Coming from the page of a chain, the shop is chosen already. */
    private function chosen(Request $request): ?Client
    {
        $id = $request->query->getString('client');

        return Ulid::isValid($id) ? $this->clients->find(Ulid::fromString($id)) : null;
    }

    private function renews(Request $request): ?Licence
    {
        $id = $request->query->getString('renews');

        if ('' === $id) {
            return null;
        }

        $licence = Ulid::isValid($id, Ulid::FORMAT_BASE_58) ? $this->licences->find(Ulid::fromBase58($id)) : null;

        if (! $licence instanceof Licence) {
            throw $this->createNotFoundException();
        }

        $this->clients->initializeArchived($licence->getClient());

        return $licence;
    }
}
