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

namespace SolidInvoice\LicensingBundle\Twig\Components;

use SolidInvoice\LicensingBundle\Form\Type\DirectInvoiceType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentWithFormTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/** Shows the fields a licence type needs as soon as it is chosen. Saving is an ordinary post to the page. */
#[AsLiveComponent]
final class DirectInvoiceForm extends AbstractController
{
    use DefaultActionTrait;
    use ComponentWithFormTrait;

    /** Adding a licence to an invoice that exists, which asks for neither the client nor the amount. */
    #[LiveProp]
    public bool $attaching = false;

    /**
     * @return FormInterface<mixed>
     */
    protected function instantiateForm(): FormInterface
    {
        return $this->createForm(DirectInvoiceType::class, null, ['attach' => $this->attaching]);
    }
}
