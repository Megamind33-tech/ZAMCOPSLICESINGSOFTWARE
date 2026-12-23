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
use SolidInvoice\ClientBundle\Enum\ChainBilling;
use SolidInvoice\ClientBundle\Form\ClientAutocompleteType;
use SolidInvoice\LicensingBundle\Action\Concerns\ReportsRefusals;
use SolidInvoice\LicensingBundle\Form\Type\ChainType;
use SolidInvoice\LicensingBundle\Form\Type\ShopType;
use SolidInvoice\LicensingBundle\Service\Chains;
use SolidInvoice\LicensingBundle\Service\CurrentActor;
use SolidInvoice\LicensingBundle\Service\ShopSheet;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Validator\Constraints as Assert;
use function array_map;
use function array_sum;
use function count;

/**
 * One chain: its shops, where the licence of each of them stands, and how the chain pays.
 */
final class ViewChain extends AbstractController
{
    use ReportsRefusals;

    public function __construct(
        private readonly Chains $chains,
        private readonly ShopSheet $sheet,
        private readonly CurrentActor $actor,
        private readonly FormFactoryInterface $forms,
    ) {
    }

    public function __invoke(Request $request, Client $client): Response
    {
        if (! $client->getChainBilling() instanceof ChainBilling) {
            throw $this->createNotFoundException();
        }

        $shop = $this->createForm(ShopType::class);
        $billing = $this->createForm(ChainType::class, ['billing' => $client->getChainBilling()], ['choose_client' => false]);
        $existing = $this->forms->createNamedBuilder('existing', FormType::class)
            ->add('client', ClientAutocompleteType::class, ['label' => 'label.client', 'constraints' => new Assert\NotNull()])
            ->getForm();
        $upload = $this->forms->createNamedBuilder('shops', FormType::class)
            // The type is only a guess from the first bytes. Whether it can be read shows soon enough.
            ->add('file', FileType::class, ['label' => 'licence.chain.upload.file', 'attr' => ['accept' => '.xlsx'], 'constraints' => [new Assert\NotNull(), new Assert\File(maxSize: '2M', extensions: ['xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream']], extensionsMessage: 'licence.chain.not_excel')]])
            ->getForm();
        $by = $this->actor->get();
        $problems = [];

        foreach ([$shop, $billing, $existing] as $form) {
            $form->handleRequest($request);

            if (! $form->isSubmitted() || ! $form->isValid()) {
                continue;
            }

            $data = $form->getData();
            [$do, $done] = match ($form) {
                $shop => [fn () => $this->chains->open($client, $data, $by), 'licence.flash.shop_added'],
                $billing => [fn () => $this->chains->setBilling($client, $data['billing'], $by), 'licence.flash.chain_saved'],
                default => [fn () => $this->chains->join($client, $data['client'], $by), 'licence.flash.shop_added'],
            };

            // A refused new shop stays filled in.
            if ($this->attempt($do, $done) || $form !== $shop) {
                return $this->redirectToRoute('_licensing_chain_view', ['id' => $client->getId()]);
            }
        }

        $upload->handleRequest($request);

        if ($upload->isSubmitted() && $upload->isValid()) {
            $file = $upload->get('file')->getData();
            $result = $this->sheet->import($client, $file instanceof UploadedFile ? $file->getPathname() : '', $by);
            $problems = $result['problems'];

            if ([] === $problems) {
                $this->addFlash('success', $this->translator->trans('licence.flash.shops_uploaded', ['%added%' => $result['added'], '%known%' => $result['known']]));

                return $this->redirectToRoute('_licensing_chain_view', ['id' => $client->getId()]);
            }
        }

        $rows = $this->chains->overview($client);

        return $this->render('@SolidInvoiceLicensing/chain.html.twig', [
            'chain' => $client,
            'rows' => $rows,
            'ready' => array_sum(array_map(static fn (array $row): int => count(array_filter($row['applications'], static fn (array $item): bool => $item['ready'])), $rows)),
            'shop' => $shop,
            'billing' => $billing,
            'existing' => $existing,
            'upload' => $upload,
            'problems' => $problems,
        ], [] === $problems ? null : new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
    }
}
