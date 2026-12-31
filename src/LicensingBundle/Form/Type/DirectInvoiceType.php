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
use Money\Currency;
use SolidInvoice\ClientBundle\Form\ClientAutocompleteType;
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidInvoice\LicensingBundle\Repository\LicenceTypeRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\MoneyType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Validator\Constraints as Assert;
use function array_filter;
use function array_values;
use function is_array;
use function is_string;

/**
 * An invoice for a client on the books: who, which licence, and the amount. Of the tariff's questions only
 * those are asked that decide what the licence says, such as how many rooms or which days.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class DirectInvoiceType extends AbstractType
{
    public function __construct(
        private readonly LicenceTypeRepository $types,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('client', ClientAutocompleteType::class, [
                'label' => 'label.client',
                'constraints' => new Assert\NotNull(),
            ])
            ->add('type', EntityType::class, [
                'label' => 'licence.field.type',
                'class' => LicenceType::class,
                'choice_label' => 'name',
                'placeholder' => 'licence.application.choose_type',
                'query_builder' => static fn (LicenceTypeRepository $repository): QueryBuilder => $repository->createQueryBuilder('t')
                    ->where('t.active = true')
                    ->orderBy('t.name'),
                'constraints' => new Assert\NotNull(),
            ]);

        $builder->addEventListener(FormEvents::PRE_SET_DATA, function (FormEvent $event): void {
            $this->ask($event->getForm(), null);
        });

        $builder->addEventListener(FormEvents::PRE_SUBMIT, function (FormEvent $event): void {
            $id = is_array($event->getData()) ? ($event->getData()['type'] ?? null) : null;
            $this->ask($event->getForm(), is_string($id) && Ulid::isValid($id) ? $this->types->find(Ulid::fromString($id)) : null);
        });
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private function ask(FormInterface $form, ?LicenceType $type): void
    {
        $form->remove('amount');
        $form->remove('answers');

        // Shown in the currency of the chosen licence. That it is more than nothing is checked on saving.
        $form->add('amount', MoneyType::class, [
            'label' => 'licence.direct.amount',
            'constraints' => new Assert\NotBlank(),
            ...($type instanceof LicenceType ? ['currency' => new Currency($type->getCurrency())] : []),
        ]);

        if (! $type instanceof LicenceType) {
            return;
        }

        $keys = array_values(array_filter([$type->getUnitsQuestion(), 'first_day', 'billing']));
        $form->add('answers', TariffAnswersType::class, ['licence_type' => $type, 'only' => $keys]);
    }
}
