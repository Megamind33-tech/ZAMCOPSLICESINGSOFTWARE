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

use Brick\Math\BigInteger;
use Brick\Math\BigNumber;
use Brick\Math\RoundingMode;
use Money\Currency;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidInvoice\LicensingBundle\Form\Type\LicenceTypeType;
use SolidInvoice\LicensingBundle\Repository\LicenceTypeRepository;
use SolidInvoice\LicensingBundle\Service\CurrentActor;
use SolidInvoice\LicensingBundle\Service\LicenceTypeEditor;
use SolidInvoice\LicensingBundle\Tariff\Tariff;
use SolidInvoice\SettingsBundle\SystemConfig;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use function array_keys;
use function round;
use function strtoupper;
use function trim;

/**
 * Adds a licence type, or changes one. The code and currency are fixed once it exists.
 */
#[IsGranted(StaffRole::ChiefLicensingOfficer->value)]
final class EditLicenceType extends AbstractController
{
    public function __construct(
        private readonly LicenceTypeEditor $editor,
        private readonly LicenceTypeRepository $types,
        private readonly SystemConfig $config,
        private readonly CurrentActor $actor,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function __invoke(Request $request, ?LicenceType $type = null): Response
    {
        $currency = $type instanceof LicenceType ? new Currency($type->getCurrency()) : $this->config->getCurrency();
        $form = $this->createForm(LicenceTypeType::class, $this->values($type), ['new' => ! $type instanceof LicenceType, 'currency' => $currency, 'tariff' => $type?->getTariff()]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // CheckBoxExtension hands checkboxes back as '1' or ''.
            /** @var array{code?: string, name: string, base_fee?: BigNumber, unit_fee?: BigNumber, unit_label?: string, validity_months: int, payment_first: string, active: string} $data */
            $data = $form->getData();
            $code = strtoupper(trim($data['code'] ?? ''));

            if (! $type instanceof LicenceType && $this->types->findOneBy(['code' => $code]) instanceof LicenceType) {
                $form->get('code')->addError(new FormError($this->translator->trans('licence.type.code_taken')));
            } else {
                $baseFee = $this->minorUnits($data['base_fee'] ?? BigInteger::zero());
                $unitFee = $this->minorUnits($data['unit_fee'] ?? BigInteger::zero());
                $type ??= new LicenceType($code, $data['name'], $currency->getCode(), $baseFee, $unitFee, $data['validity_months']);
                $type->describe($data['name'], $data['unit_label'] ?? $type->getUnitLabel(), $data['validity_months'], (bool) $data['payment_first']);
                $type->reprice($baseFee, $unitFee);

                if ($type->getTariff() instanceof Tariff) {
                    $type->setRates($this->rates($type->getTariff(), $data));
                }

                (bool) $data['active'] ? $type->activate() : $type->deactivate();

                $this->editor->save($type, $this->actor->get());
                $this->addFlash('success', 'licence.flash.type_saved');

                return $this->redirectToRoute('_licensing_types');
            }
        }

        return $this->render('@SolidInvoiceLicensing/type_form.html.twig', ['form' => $form, 'type' => $type]);
    }

    /**
     * @return array<string, mixed>
     */
    private function values(?LicenceType $type): array
    {
        if (! $type instanceof LicenceType) {
            return ['unit_label' => 'venue', 'validity_months' => 12, 'payment_first' => true, 'active' => true];
        }

        $rates = [];

        foreach ($type->getRates() as $rate => $value) {
            $rates['rate_' . $rate] = Tariff::isPercentage($rate) ? $value / 100 : BigInteger::of($value);
        }

        return $rates + [
            'name' => $type->getName(),
            'base_fee' => $type->getBaseFee(),
            'unit_fee' => $type->getUnitFee(),
            'unit_label' => $type->getUnitLabel(),
            'validity_months' => $type->getValidityMonths(),
            'payment_first' => $type->isPaymentRequiredBeforeIssue(),
            'active' => $type->isActive(),
        ];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, int>
     */
    private function rates(Tariff $tariff, array $data): array
    {
        $rates = [];

        foreach (array_keys($tariff->getDefaultRates()) as $rate) {
            $value = $data['rate_' . $rate];
            $rates[$rate] = $value instanceof BigNumber ? $this->minorUnits($value)->toInt() : (int) round((float) $value * 100);
        }

        return $rates;
    }

    private function minorUnits(BigNumber $amount): BigInteger
    {
        return $amount->toScale(0, RoundingMode::HalfUp)->toBigInteger();
    }
}
