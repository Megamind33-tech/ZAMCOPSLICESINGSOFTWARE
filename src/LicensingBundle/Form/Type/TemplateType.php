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

use SolidInvoice\LicensingBundle\Service\DocumentTemplates;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * What a design is saved with: the page as it was drawn, and the details of the office that are printed on it.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class TemplateType extends AbstractType
{
    private const array LENGTHS = ['address' => 160, 'tpin' => 20, 'organisation_name' => 40, 'organisation_full_name' => 80, 'ministry_line' => 80, 'email' => 80, 'website' => 80];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('design', HiddenType::class);

        foreach (DocumentTemplates::OFFICE as $placeholder => $field) {
            $length = self::LENGTHS[$field] ?? 60;

            $builder->add($field, 'address' === $field ? TextareaType::class : TextType::class, [
                'label' => 'licence.template.fact.' . $placeholder,
                'required' => 'organisation_name' === $field,
                'attr' => ['maxlength' => $length, 'data-placeholder' => $placeholder, 'data-action' => 'designer#office'],
                'constraints' => [new Assert\Length(max: $length), ...('organisation_name' === $field ? [new Assert\NotBlank()] : [])],
            ]);
        }

        $builder->add('everywhere', CheckboxType::class, [
            'label' => 'licence.template.everywhere',
            'help' => 'licence.template.everywhere_help',
            'required' => false,
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'template';
    }
}
