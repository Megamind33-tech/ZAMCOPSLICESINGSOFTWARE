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
use SolidInvoice\ClientBundle\Repository\ClientRepository;
use SolidInvoice\LicensingBundle\Action\Concerns\ReportsRefusals;
use SolidInvoice\LicensingBundle\Form\Type\ChainType;
use SolidInvoice\LicensingBundle\Service\Chains;
use SolidInvoice\LicensingBundle\Service\CurrentActor;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The chains of shops, and the way to make a client one.
 */
final class ListChains extends AbstractController
{
    use ReportsRefusals;

    public function __construct(
        private readonly Chains $chains,
        private readonly ClientRepository $clients,
        private readonly CurrentActor $actor,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $form = $this->createForm(ChainType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{client: Client, billing: ChainBilling} $data */
            $data = $form->getData();

            return $this->attempt(fn () => $this->chains->setBilling($data['client'], $data['billing'], $this->actor->get()), 'licence.flash.chain_saved')
                ? $this->redirectToRoute('_licensing_chain_view', ['id' => $data['client']->getId()])
                : $this->redirectToRoute('_licensing_chains');
        }

        $chains = [];

        foreach ($this->clients->findBy(['chainBilling' => ChainBilling::cases()], ['name' => 'ASC']) as $chain) {
            $chains[] = ['client' => $chain, 'shops' => $this->clients->count(['chain' => $chain])];
        }

        return $this->render('@SolidInvoiceLicensing/chains.html.twig', ['chains' => $chains, 'form' => $form]);
    }
}
