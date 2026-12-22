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

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * @extends AbstractType<array<string, mixed>>
 */
final class DecisionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // The workflow refuses to approve what the assessor advised against, so it is not offered.
        $approve = $options['can_approve'] ? ['licence.decision.approve' => true] : [];

        $builder->add('approve', ChoiceType::class, [
            'label' => 'licence.field.decision',
            'choices' => [...$approve, 'licence.decision.reject' => false],
            'expanded' => true,
            'constraints' => new Assert\NotNull(),
        ]);

        $builder->add('reason', TextareaType::class, [
            'label' => 'licence.field.reason',
            'constraints' => new Assert\NotBlank(),
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefault('can_approve', true);
        $resolver->setAllowedTypes('can_approve', 'bool');
    }
}
