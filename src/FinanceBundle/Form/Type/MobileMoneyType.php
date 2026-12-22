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

namespace SolidInvoice\FinanceBundle\Form\Type;

use Money\Currency;
use Override;
use SolidInvoice\FinanceBundle\Lenco\MobileMoney;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\MoneyType;
use Symfony\Component\Form\Extension\Core\Type\TelType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Regex;
use function preg_replace;

/**
 * @extends AbstractType<array{amount: mixed, network: string, phone: string}>
 */
final class MobileMoneyType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('network', ChoiceType::class, [
                'label' => 'mobile_money.network',
                'choices' => ['Airtel Money' => 'airtel', 'MTN MoMo' => 'mtn', 'Zamtel Money' => 'zamtel'],
                'choice_translation_domain' => false,
                'expanded' => true,
                'constraints' => new NotBlank(message: 'mobile_money.network'),
            ])
            ->add('phone', TelType::class, [
                'label' => 'mobile_money.phone',
                'help' => 'mobile_money.phone_help',
                'attr' => ['placeholder' => '0977 123 456', 'autocomplete' => 'tel-national', 'inputmode' => 'tel'],
                'constraints' => [
                    new NotBlank(message: 'mobile_money.phone'),
                    new Regex('/^0[579][5-8]\d{7}$/', message: 'mobile_money.phone'),
                ],
            ])
            ->add('amount', MoneyType::class, [
                'label' => 'mobile_money.amount',
                'help' => 'mobile_money.amount_help',
                'currency' => new Currency(MobileMoney::CURRENCY),
                'constraints' => new NotBlank(),
            ]);

        // People write their number as 0977 123 456, 260977123456 or +260-977-123456.
        $builder->get('phone')->addModelTransformer(new CallbackTransformer(
            static fn (?string $phone): string => (string) $phone,
            static fn (?string $phone): string => (string) preg_replace(['/[\s().-]+/', '/^(?:\+|00)?260(?=[579]\d{8}$)/'], ['', '0'], (string) $phone),
        ));
    }

    #[Override]
    public function getBlockPrefix(): string
    {
        return 'mobile_money';
    }
}
