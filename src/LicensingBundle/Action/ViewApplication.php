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
use SolidInvoice\ClientBundle\Repository\ClientRepository;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\FinanceBundle\Repository\PaymentVerificationRepository;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\LicensingBundle\Action\Concerns\ReportsRefusals;
use SolidInvoice\LicensingBundle\Entity\Assessment;
use SolidInvoice\LicensingBundle\Entity\Decision;
use SolidInvoice\LicensingBundle\Entity\Licence;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Enum\ApplicationStatus;
use SolidInvoice\LicensingBundle\Form\Type\AssessmentType;
use SolidInvoice\LicensingBundle\Form\Type\DecisionType;
use SolidInvoice\LicensingBundle\Message\SendToClient;
use SolidInvoice\LicensingBundle\Repository\LicenceApplicationRepository;
use SolidInvoice\LicensingBundle\Service\ClientPapers;
use SolidInvoice\LicensingBundle\Service\CurrentActor;
use SolidInvoice\LicensingBundle\Service\LicensingWorkflow;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * One application from start to finish: what has happened, and the one thing to do next.
 */
final class ViewApplication extends AbstractController
{
    use ReportsRefusals;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly LicensingWorkflow $workflow,
        private readonly PaymentVerificationRepository $verifications,
        private readonly ClientRepository $clients,
        private readonly LicenceApplicationRepository $applications,
        private readonly CurrentActor $actor,
        private readonly ClientPapers $papers,
    ) {
    }

    public function __invoke(Request $request, LicenceApplication $application): Response
    {
        $this->clients->initializeArchived($application->getClient());
        $assessment = $this->entityManager->getRepository(Assessment::class)->findOneBy(['application' => $application]);
        $assessedByMe = $assessment instanceof Assessment && $assessment->getAssessorId() === $this->actor->get()->id;
        $form = $this->stepForm($application, $assessment, $assessedByMe);
        $form?->handleRequest($request);

        if ($form instanceof FormInterface && $form->isSubmitted() && $form->isValid()) {
            /** @var array{answers: array<string, mixed>, recommended: bool, notes: string}|array{approve: bool, reason: string} $data */
            $data = $form->getData();

            if (isset($data['notes'])) {
                $this->attempt(fn () => $this->workflow->assess($application, $data['answers'], $data['recommended'], $data['notes'], $this->actor->get()), 'licence.flash.assessed');
            } else {
                $this->attempt(fn () => $this->workflow->decide($application, $data['approve'], $data['reason'], $this->actor->get()), $data['approve'] ? 'licence.flash.approved' : 'licence.flash.rejected');
            }

            return $this->redirectToRoute('_licensing_application_view', ['id' => $application->getId()?->toBase58()]);
        }

        $invoice = $this->applications->findVisibleInvoice($application);
        $unconfirmed = $invoice instanceof Invoice ? $this->verifications->findUnconfirmedPayments($invoice) : [];
        $paid = $invoice instanceof Invoice && InvoiceStatus::Paid === $invoice->getStatus() && ! $invoice->getBalance()->isPositive();

        return $this->render('@SolidInvoiceLicensing/application_view.html.twig', [
            'application' => $application,
            'estimate' => ApplicationStatus::Submitted === $application->getStatus() ? $this->papers->find(SendToClient::ESTIMATE, (string) $application->getId()) : null,
            'invoice' => $invoice,
            'hidden' => ! $invoice instanceof Invoice && $application->getInvoice() instanceof Invoice,
            'assessment' => $assessment,
            'assessedByMe' => $assessedByMe,
            'decision' => $this->entityManager->getRepository(Decision::class)->findOneBy(['application' => $application]),
            'licence' => $this->entityManager->getRepository(Licence::class)->findOneBy(['application' => $application]),
            'unconfirmed' => $unconfirmed,
            'paid' => $paid && [] === $unconfirmed,
            'form' => $form,
        ]);
    }

    /**
     * @return FormInterface<mixed>|null
     */
    private function stepForm(LicenceApplication $application, ?Assessment $assessment, bool $assessedByMe): ?FormInterface
    {
        if (ApplicationStatus::Submitted === $application->getStatus() && $this->isGranted(StaffRole::Assessor->value)) {
            return $this->createForm(AssessmentType::class, ['answers' => $application->getAnswers()], ['licence_type' => $application->getLicenceType()]);
        }

        if (ApplicationStatus::Assessed === $application->getStatus() && $assessment instanceof Assessment && ! $assessedByMe && $this->isGranted(StaffRole::Approver->value)) {
            return $this->createForm(DecisionType::class, null, ['can_approve' => $assessment->isRecommended()]);
        }

        return null;
    }
}
