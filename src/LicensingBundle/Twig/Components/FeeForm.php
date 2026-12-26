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

use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidInvoice\LicensingBundle\Exception\LicensingException;
use SolidInvoice\LicensingBundle\Form\Type\ApplicationType;
use SolidInvoice\LicensingBundle\Form\Type\AssessmentType;
use SolidInvoice\LicensingBundle\Tariff\FeeCalculation;
use SolidInvoice\LicensingBundle\Tariff\TariffCalculator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentWithFormTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use function is_array;

/**
 * The application or assessment form: asks what the tariff needs and shows the fee while it is
 * filled in. Saving is an ordinary post to the page, which works the fee out again.
 */
#[AsLiveComponent]
final class FeeForm extends AbstractController
{
    use DefaultActionTrait;
    use ComponentWithFormTrait;

    /** Set when assessing. */
    #[LiveProp]
    public ?LicenceApplication $assessing = null;

    /** Set when renewing. */
    #[LiveProp]
    public ?LicenceType $type = null;

    #[LiveProp]
    public string $cancel = '';

    #[LiveProp]
    public string $submit = '';

    /** A second button, to send only an estimate. */
    #[LiveProp]
    public string $estimate = '';

    private ?string $missing = null;

    public function __construct(
        private readonly TariffCalculator $calculator,
    ) {
    }

    public function getLicenceType(): ?LicenceType
    {
        $chosen = $this->valueOf('type');

        return $this->assessing?->getLicenceType() ?? $this->type ?? ($chosen instanceof LicenceType ? $chosen : null);
    }

    private function getClient(): ?Client
    {
        $chosen = $this->valueOf('client');

        return $this->assessing?->getClient() ?? ($chosen instanceof Client ? $chosen : null);
    }

    public function getFee(): ?FeeCalculation
    {
        $type = $this->getLicenceType();
        $answers = $this->valueOf('answers');

        if (! $type instanceof LicenceType || ! is_array($answers)) {
            return null;
        }

        try {
            return $this->calculator->calculate($type, TariffCalculator::withChain($this->getClient(), $type, $answers));
        } catch (LicensingException $exception) {
            $this->missing = $exception->getMessage();

            return null;
        }
    }

    /**
     * Why there is no fee yet. Known after getFee().
     */
    public function getMissing(): ?string
    {
        return $this->missing;
    }

    /**
     * The first time, the page hands over the view of its own form. After that the component has one itself.
     */
    private function valueOf(string $field): mixed
    {
        if ($this->form instanceof FormInterface) {
            return $this->form->has($field) ? $this->form->get($field)->getData() : null;
        }

        return ($this->getFormView()->children[$field] ?? null)?->vars['data'];
    }

    /**
     * @return FormInterface<mixed>
     */
    protected function instantiateForm(): FormInterface
    {
        if ($this->assessing instanceof LicenceApplication) {
            return $this->createForm(AssessmentType::class, null, ['licence_type' => $this->assessing->getLicenceType()]);
        }

        return $this->createForm(ApplicationType::class, null, ['licence_type' => $this->type]);
    }
}
