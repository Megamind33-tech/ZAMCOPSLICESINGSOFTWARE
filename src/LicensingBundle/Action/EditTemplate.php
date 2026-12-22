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

use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\LicensingBundle\Entity\DocumentTemplate;
use SolidInvoice\LicensingBundle\Enum\DocumentKind;
use SolidInvoice\LicensingBundle\Exception\LicensingException;
use SolidInvoice\LicensingBundle\Form\Type\TemplateType;
use SolidInvoice\LicensingBundle\Service\CurrentActor;
use SolidInvoice\LicensingBundle\Service\DocumentPdf;
use SolidInvoice\LicensingBundle\Service\DocumentRenderer;
use SolidInvoice\LicensingBundle\Service\DocumentTemplates;
use SolidInvoice\LicensingBundle\Service\DocumentValues;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Changes how receipts and licences look, next to a live example. Publishing makes a new
 * version; documents that were already issued stay as they are.
 */
#[IsGranted(StaffRole::Administrator->value)]
final class EditTemplate extends AbstractController
{
    /** Design for clients like this one too, or their licence runs over to a second page. */
    private const array LONG = [
        'client' => 'The Sample Hospitality and Entertainment Company Limited, Lusaka',
        'client_address' => 'Plot 12345, Great East Road, next to the shopping mall, Rhodes Park, Lusaka, Lusaka Province, 10101, Zambia',
    ];

    public function __construct(
        private readonly DocumentTemplates $templates,
        private readonly DocumentRenderer $renderer,
        private readonly DocumentValues $values,
        private readonly DocumentPdf $pdf,
        private readonly CurrentActor $actor,
    ) {
    }

    public function __invoke(Request $request, DocumentKind $kind = DocumentKind::Licence, bool $preview = false): Response
    {
        $current = $this->templates->current($kind);
        $opened = $request->query->has('version') ? $this->templates->version($kind, $request->query->getInt('version')) : $current;

        if (! $opened instanceof DocumentTemplate) {
            throw $this->createNotFoundException();
        }

        $before = DocumentTemplates::settingsOf($opened);
        $form = $this->createForm(TemplateType::class, TemplateType::fromSettings($before), ['kind' => $kind]);
        $form->handleRequest($request);
        /** @var array<string, mixed> $data */
        $data = $form->getData();

        if ($preview) {
            foreach ($form as $name => $field) {
                // A file that will not be accepted is not shown either.
                if ($data[$name] instanceof UploadedFile && ! $field->isValid()) {
                    $data[$name] = null;
                }
            }

            return $this->preview($kind, TemplateType::toSettings($kind, $data, $before), $request->request->has('pdf'));
        }

        if ($form->isSubmitted() && $form->isValid()) {
            $settings = TemplateType::toSettings($kind, $data, $before);

            try {
                if (! $this->pdf->fitsOnePage($this->example($kind, $settings, self::LONG))) {
                    throw LicensingException::because('This no longer fits on one page. Shorten the text.');
                }

                $published = $this->templates->change($kind, $settings, (bool) $data['everywhere'], $this->actor->get());
                $this->addFlash([] === $published ? 'info' : 'success', [] === $published ? 'licence.flash.template_unchanged' : 'licence.flash.template_published');

                return $this->redirectToRoute('_licensing_templates', ['kind' => $kind->value]);
            } catch (LicensingException $exception) {
                $form->addError(new FormError($exception->getMessage()));
            }
        }

        return $this->render('@SolidInvoiceLicensing/template_edit.html.twig', [
            'kind' => $kind,
            'kinds' => DocumentKind::cases(),
            'current' => $current,
            'opened' => $opened,
            'history' => $this->templates->history($kind),
            'groups' => DocumentTemplates::fields($kind),
            'placeholders' => DocumentTemplates::placeholders($kind),
            'form' => $form,
            'example' => $this->example($kind, $form->isSubmitted() ? TemplateType::toSettings($kind, $data, $before) : $before),
        ]);
    }

    /**
     * @param array<string, string> $settings
     */
    private function preview(DocumentKind $kind, array $settings, bool $asPdf): Response
    {
        $html = $this->example($kind, $settings);

        return $asPdf
            ? new Response($this->pdf->generate($html, sample: true), headers: ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="sample.pdf"'])
            : new Response($html);
    }

    /**
     * @param array<string, string> $settings
     * @param array<string, string> $particulars other than the usual ones
     */
    private function example(DocumentKind $kind, array $settings, array $particulars = []): string
    {
        return $this->renderer->render($this->templates->draft($kind, $settings), $particulars + $this->values->sample($kind));
    }
}
