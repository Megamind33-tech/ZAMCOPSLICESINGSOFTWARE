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
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Validator\Constraints as Assert;
use function is_array;
use function is_string;

/**
 * @extends AbstractType<array<string, mixed>>
 */
final class ApplicationType extends AbstractType
{
    public function __construct(
        private readonly LicenceTypeRepository $types,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // A renewal is always for the same client and licence type.
        if (null === $options['licence_type']) {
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

        $builder->addEventListener(FormEvents::PRE_SET_DATA, function (FormEvent $event) use ($options): void {
            $this->ask($event->getForm(), $options['licence_type']);
        });

        $builder->addEventListener(FormEvents::PRE_SUBMIT, function (FormEvent $event) use ($options): void {
            $id = is_array($event->getData()) ? ($event->getData()['type'] ?? null) : null;
            $type = is_string($id) && Ulid::isValid($id) ? $this->types->find(Ulid::fromString($id)) : null;
            $this->ask($event->getForm(), $options['licence_type'] ?? $type);
        });
    }

    /**
     * What there is to say depends on the licence type.
     *
     * @param FormInterface<mixed> $form
     */
    private function ask(FormInterface $form, ?LicenceType $type): void
    {
        $form->remove('answers');

        if ($type instanceof LicenceType) {
            $form->add('answers', TariffAnswersType::class, ['licence_type' => $type]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        // Set for a renewal. The answers of a type chosen before may still be posted after changing it.
        $resolver->setDefaults(['licence_type' => null, 'allow_extra_fields' => true]);
        $resolver->setAllowedTypes('licence_type', ['null', LicenceType::class]);
    }
}
