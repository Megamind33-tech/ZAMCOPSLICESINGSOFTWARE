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

use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidInvoice\LicensingBundle\Tariff\Tariff;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * @extends AbstractType<array<string, mixed>>
 */
final class AssessmentType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var LicenceType $type */
        $type = $options['licence_type'];

        if ($type->getTariff() instanceof Tariff) {
            $builder->add('answers', TariffAnswersType::class, ['licence_type' => $type]);
        } else {
            $builder->add('verified_units', IntegerType::class, [
            'label' => 'licence.field.verified_units',
            'help' => 'licence.assessment.units_help',
            'attr' => ['min' => 1],
            'constraints' => [new Assert\NotNull(), new Assert\Range(min: 1, max: 1_000_000)],
        ]);

        }

        $builder->add('recommended', ChoiceType::class, [
            'label' => 'licence.field.recommendation',
            'choices' => ['licence.assessment.recommend' => true, 'licence.assessment.not_recommend' => false],
            'expanded' => true,
            'constraints' => new Assert\NotNull(),
        ]);

        $builder->add('notes', TextareaType::class, [
            'label' => 'licence.field.notes',
            'constraints' => new Assert\NotBlank(),
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('licence_type');
        $resolver->setAllowedTypes('licence_type', LicenceType::class);
    }
}
