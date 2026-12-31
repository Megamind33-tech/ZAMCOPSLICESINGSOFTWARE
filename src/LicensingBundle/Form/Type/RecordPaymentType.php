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
use SolidInvoice\FinanceBundle\Service\PaymentProofs;
use SolidInvoice\PaymentBundle\Entity\PaymentMethod;
use SolidInvoice\PaymentBundle\Repository\PaymentMethodRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\MoneyType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * @extends AbstractType<array<string, mixed>>
 */
final class RecordPaymentType extends AbstractType
{
    public function __construct(
        private readonly PaymentProofs $proofs,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('client', ClientAutocompleteType::class, [
                'label' => 'label.client',
                'constraints' => new Assert\NotNull(),
            ])
            ->add('amount', MoneyType::class, [
                'label' => 'payment.list.grid.amount',
                'constraints' => new Assert\NotBlank(),
            ])
            ->add('method', EntityType::class, [
                'label' => 'payment.method.label',
                'class' => PaymentMethod::class,
                'choice_label' => 'name',
                'placeholder' => 'payment.form.payment_method.placeholder',
                // Money that somebody has to check: not the gateways, which confirm by themselves, nor the client's own credit.
                'query_builder' => static fn (PaymentMethodRepository $repository): QueryBuilder => $repository->createQueryBuilder('m')
                    ->where('m.enabled = true')
                    ->andWhere('m.factoryName = :offline')
                    ->andWhere('m.gatewayName != :credit')
                    ->setParameter('offline', PaymentMethod::FACTORY_OFFLINE)
                    ->setParameter('credit', 'credit')
                    ->orderBy('m.name'),
                'constraints' => new Assert\NotNull(),
            ])
            ->add('reference', TextType::class, [
                'label' => 'payment.reference.label',
                'help' => 'licence.record_payment.reference_help',
                'attr' => ['maxlength' => 190],
                'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 190)],
            ])
            ->add('paidAt', DateType::class, [
                'label' => 'payment.receipt.payment_date',
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'constraints' => [new Assert\NotNull(), new Assert\LessThanOrEqual('today')],
            ])
            ->add('proof', FileType::class, [
                'label' => 'payment.proof.label',
                'help' => 'payment.proof.help',
                'attr' => ['accept' => 'application/pdf,image/jpeg,image/png,image/webp'],
                'constraints' => [new Assert\NotNull(message: 'payment.proof.required'), ...$this->proofs->constraints()],
            ])
            ->add('proofMatches', CheckboxType::class, [
                'label' => 'payment.proof.matches',
                'constraints' => new Assert\IsTrue(message: 'payment.proof.must_match'),
            ]);
    }
}
