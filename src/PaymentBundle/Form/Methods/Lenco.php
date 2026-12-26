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

namespace SolidInvoice\PaymentBundle\Form\Methods;

use Override;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * @extends AbstractType<array{api_token: string, sandbox: bool}>
 */
final class Lenco extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('api_token', PasswordType::class, [
                'label' => 'payment.gateway.field.lenco.api_token.label',
                'help' => 'payment.gateway.field.lenco.api_token.help',
                'constraints' => new NotBlank(),
                'always_empty' => false,
                // A pasted token often brings a space with it, and Lenco then refuses it.
                'trim' => true,
                // Otherwise the browser puts the password of whoever is signed in here.
                'attr' => ['autocomplete' => 'new-password'],
            ])
            ->add('public_key', TextType::class, [
                'label' => 'payment.gateway.field.lenco.public_key.label',
                'help' => 'payment.gateway.field.lenco.public_key.help',
                'required' => false,
                'trim' => true,
                'attr' => ['autocomplete' => 'off'],
            ])
            ->add('sandbox', CheckboxType::class, [
                'label' => 'payment.gateway.field.lenco.sandbox.label',
                'help' => 'payment.gateway.field.lenco.sandbox.help',
                'required' => false,
            ]);
    }

    #[Override]
    public function getBlockPrefix(): string
    {
        return 'lenco';
    }
}
