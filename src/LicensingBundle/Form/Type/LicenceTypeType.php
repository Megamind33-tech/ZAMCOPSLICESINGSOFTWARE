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

namespace SolidInvoice\LicensingBundle\Form\Type;

use Brick\Math\BigNumber;
use Money\Currency;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\MoneyType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * @extends AbstractType<array<string, mixed>>
 */
final class LicenceTypeType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        if ($options['new']) {
            $builder->add('code', TextType::class, [
                'label' => 'licence.type.code',
                'help' => 'licence.type.code_help',
                'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 20)],
            ]);
        }

        $builder->add('name', TextType::class, [
            'label' => 'label.name',
            'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 150)],
        ]);

        $notNegative = new Assert\Callback(static function (?BigNumber $value, ExecutionContextInterface $context): void {
            if ($value instanceof BigNumber && $value->isNegative()) {
                $context->buildViolation('licence.fee.negative')->addViolation();
            }
        });

        $builder->add('base_fee', MoneyType::class, ['label' => 'licence.type.base_fee', 'currency' => $options['currency'], 'constraints' => $notNegative]);
        $builder->add('unit_fee', MoneyType::class, ['label' => 'licence.type.unit_fee', 'currency' => $options['currency'], 'constraints' => $notNegative]);

        $builder->add('unit_label', TextType::class, [
            'label' => 'licence.type.unit_label',
            'help' => 'licence.type.unit_label_help',
            'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 40)],
        ]);

        $builder->add('validity_months', IntegerType::class, [
            'label' => 'licence.type.validity_months',
            'attr' => ['min' => 1],
            'constraints' => [new Assert\NotNull(), new Assert\Range(min: 1, max: 120)],
        ]);

        $builder->add('payment_first', CheckboxType::class, ['label' => 'licence.type.payment_first', 'required' => false]);
        $builder->add('active', CheckboxType::class, ['label' => 'licence.type.active', 'required' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired(['new', 'currency']);
        $resolver->setAllowedTypes('new', 'bool');
        $resolver->setAllowedTypes('currency', Currency::class);
    }
}
