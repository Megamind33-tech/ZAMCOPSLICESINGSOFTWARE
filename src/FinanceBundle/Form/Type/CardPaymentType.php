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
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\MoneyType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * @extends AbstractType<array{amount: mixed, email: string}>
 */
final class CardPaymentType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('email', EmailType::class, [
                'label' => 'card_payment.email',
                'help' => 'card_payment.email_help',
                'attr' => ['autocomplete' => 'email'],
                'constraints' => [new NotBlank(message: 'card_payment.email'), new Email(message: 'card_payment.email')],
            ])
            ->add('amount', MoneyType::class, [
                'label' => 'mobile_money.amount',
                'help' => 'mobile_money.amount_help',
                'currency' => new Currency(MobileMoney::CURRENCY),
                'constraints' => new NotBlank(),
            ]);
    }

    #[Override]
    public function getBlockPrefix(): string
    {
        return 'card_payment';
    }
}
