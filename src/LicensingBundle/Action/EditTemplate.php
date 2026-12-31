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

use const JSON_THROW_ON_ERROR;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\LicensingBundle\Design\Design;
use SolidInvoice\LicensingBundle\Design\Fonts;
use SolidInvoice\LicensingBundle\Design\OriginalDesign;
use SolidInvoice\LicensingBundle\Entity\DocumentTemplate;
use SolidInvoice\LicensingBundle\Enum\DocumentKind;
use SolidInvoice\LicensingBundle\Exception\LicensingException;
use SolidInvoice\LicensingBundle\Form\Type\TemplateType;
use SolidInvoice\LicensingBundle\Service\CurrentActor;
use SolidInvoice\LicensingBundle\Service\DocumentPdf;
use SolidInvoice\LicensingBundle\Service\DocumentRenderer;
use SolidInvoice\LicensingBundle\Service\DocumentTemplates;
use SolidInvoice\LicensingBundle\Service\DocumentValues;
use SolidInvoice\LicensingBundle\Service\Signatures;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use function array_combine;
use function array_map;
use function json_decode;
use function str_replace;

/**
 * The designer for receipts and licences. Publishing makes a new version; documents that were
 * already issued stay as they are.
 */
#[IsGranted(StaffRole::Administrator->value)]
final class EditTemplate extends AbstractController
{
    public function __construct(
        private readonly DocumentTemplates $templates,
        private readonly DocumentRenderer $renderer,
        private readonly DocumentValues $values,
        private readonly Signatures $signatures,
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
        $form = $this->createForm(TemplateType::class, ['design' => DocumentRenderer::design($opened)->toJson()] + $before);
        $form->handleRequest($request);
        /** @var array<string, mixed> $data */
        $data = $form->getData();

        if ($preview) {
            try {
                $html = $this->renderer->render($this->templates->draft($kind, $this->settings($kind, $data, $before)), $this->values->sample($kind));
            } catch (LicensingException $exception) {
                return new Response($exception->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY, ['Content-Type' => 'text/plain; charset=UTF-8']);
            }

            return new Response($this->pdf->generate($html, sample: true), headers: ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="sample.pdf"']);
        }

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                return $this->save($request, $kind, $this->settings($kind, $data, $before), (bool) $data['everywhere']);
            } catch (LicensingException $exception) {
                $form->addError(new FormError($exception->getMessage()));
            }
        }

        $names = DocumentTemplates::placeholders($kind);
        $facts = DocumentRenderer::facts($before, $this->values->sample($kind));

        return $this->render('@SolidInvoiceLicensing/designer.html.twig', [
            'kind' => $kind,
            'kinds' => DocumentKind::cases(),
            'current' => $current,
            'opened' => $opened,
            'history' => $this->templates->history($kind),
            'placeholders' => $names,
            'blocks' => Design::BLOCKS[$kind->value],
            'fonts' => Fonts::FAMILIES,
            'form' => $form,
            'config' => [
                'original' => json_decode(OriginalDesign::of($kind, $before)->toJson(), true, flags: JSON_THROW_ON_ERROR),
                'facts' => $facts,
                'blocks' => $this->renderer->blocks($kind, $facts),
                // The same with the names of the facts in it, for when such a part is taken apart.
                'apart' => $this->renderer->blocks($kind, array_map(static fn (string $name): string => '{{' . $name . '}}', array_combine($names, $names))),
                'logo' => $this->renderer->logo($before),
                'signatures' => (object) $this->signatures->pictures(),
                'qr' => $this->renderer->qr($facts['verification_url']),
            ],
        ]);
    }

    /**
     * @param array<string, string> $settings
     */
    private function save(Request $request, DocumentKind $kind, array $settings, bool $everywhere): Response
    {
        if ($request->request->has('keep')) {
            $kept = $this->templates->keep($kind, $settings, $this->actor->get());
            $this->addFlash('success', 'licence.flash.template_saved');

            return $this->redirectToRoute('_licensing_templates', ['kind' => $kind->value, 'version' => $kept->getVersion()]);
        }

        $published = $this->templates->change($kind, $settings, $everywhere, $this->actor->get());
        $this->addFlash([] === $published ? 'info' : 'success', [] === $published ? 'licence.flash.template_unchanged' : 'licence.flash.template_published');

        return $this->redirectToRoute('_licensing_templates', ['kind' => $kind->value]);
    }

    /**
     * @param array<string, mixed>  $data
     * @param array<string, string> $before
     *
     * @return array<string, string>
     */
    private function settings(DocumentKind $kind, array $data, array $before): array
    {
        $settings = $before;

        foreach (DocumentTemplates::OFFICE as $field) {
            $settings[$field] = str_replace("\r\n", "\n", (string) ($data[$field] ?? ''));
        }

        $design = Design::fromJson($kind, (string) ($data['design'] ?? ''))->toJson();

        // Read back like the other one, as a number can be written in more than one way.
        if ($design !== Design::fromJson($kind, DocumentRenderer::design($this->templates->draft($kind, $before))->toJson())->toJson()) {
            $settings['design'] = $design;
        }

        return $settings;
    }
}
