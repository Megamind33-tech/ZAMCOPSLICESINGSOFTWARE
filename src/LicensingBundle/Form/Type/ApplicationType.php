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

use Doctrine\ORM\QueryBuilder;
use SolidInvoice\ClientBundle\Form\ClientAutocompleteType;
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidInvoice\LicensingBundle\Repository\LicenceTypeRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * @extends AbstractType<array<string, mixed>>
 */
final class ApplicationType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // A renewal is always for the same client and licence type.
        if (! $options['renewal']) {
            $builder->add('client', ClientAutocompleteType::class, [
                'label' => 'label.client',
                'constraints' => new Assert\NotNull(),
            ]);

            $builder->add('type', EntityType::class, [
                'label' => 'licence.field.type',
                'class' => LicenceType::class,
                'choice_label' => 'name',
                'placeholder' => 'licence.application.choose_type',
                'query_builder' => static fn (LicenceTypeRepository $repository): QueryBuilder => $repository->createQueryBuilder('t')
                    ->where('t.active = true')
                    ->orderBy('t.name'),
                'constraints' => new Assert\NotNull(),
            ]);
        }

        $builder->add('units', IntegerType::class, [
            'label' => 'licence.field.declared_units',
            'help' => 'licence.application.units_help',
            'attr' => ['min' => 1],
            'constraints' => [new Assert\NotNull(), new Assert\Range(min: 1, max: 1_000_000)],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefault('renewal', false);
        $resolver->setAllowedTypes('renewal', 'bool');
    }
}
