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

use SolidInvoice\ClientBundle\Enum\ChainBilling;
use SolidInvoice\ClientBundle\Form\ClientAutocompleteType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Which client is a chain, and who pays for its shops.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class ChainType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        if ($options['choose_client']) {
            $builder->add('client', ClientAutocompleteType::class, ['label' => 'licence.chain.head_office', 'constraints' => new Assert\NotNull()]);
        }

        $builder->add('billing', EnumType::class, [
            'label' => 'licence.chain.billing.label',
            'class' => ChainBilling::class,
            'choice_label' => static fn (ChainBilling $billing): string => 'licence.chain.billing.' . $billing->value,
            'expanded' => true,
            'constraints' => new Assert\NotNull(),
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['choose_client' => true]);
        $resolver->setAllowedTypes('choose_client', 'bool');
    }
}
