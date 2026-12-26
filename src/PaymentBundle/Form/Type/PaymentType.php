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

namespace SolidInvoice\PaymentBundle\Form\Type;

use const FILTER_VALIDATE_BOOLEAN;
use Brick\Math\BigNumber;
use Doctrine\Persistence\ManagerRegistry;
use Money\Currency;
use Override;
use SolidInvoice\FinanceBundle\Service\PaymentProofs;
use SolidInvoice\PaymentBundle\Entity\PaymentMethod;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\MoneyType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\StimulusBundle\Helper\StimulusHelper;
use function array_filter;
use function array_values;
use function filter_var;

/**
 * @see \SolidInvoice\PaymentBundle\Tests\Form\Type\PaymentTypeTest
 * @extends AbstractType<array{payment_method: mixed, amount: string, capture_online: bool, send_receipt: bool, reference: mixed, notes: string}>
 */
class PaymentType extends AbstractType
{
    private const string STIMULUS_CONTROLLER = 'capture_payment';

    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly StimulusHelper $stimulusHelper,
        #[Autowire(env: 'bool:SOLIDINVOICE_SINGLE_OFFICE')]
        private readonly bool $singleOffice = false,
        private readonly ?PaymentProofs $proofs = null,
        private readonly ?TranslatorInterface $translator = null,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $paymentMethodRepository = $this->registry->getRepository(PaymentMethod::class);

        $attributes = $this->stimulusHelper->createStimulusAttributes();
        $attributes->addTarget(self::STIMULUS_CONTROLLER, 'paymentMethod');

        $methods = $paymentMethodRepository->getAvailablePaymentMethods($options['user'] !== null);

        // An offline payment counts as received the moment it is recorded, so only somebody signed in may record one.
        if (null === $options['user']) {
            $methods = array_values(array_filter($methods, static fn (PaymentMethod $method): bool => ! $method->isOffline()));
        }

        $builder->add(
            'payment_method',
            EntityType::class,
            [
                'class' => PaymentMethod::class,
                'choices' => $methods,
                'required' => true,
                'preferred_choices' => $options['preferred_choices'],
                'constraints' => new Assert\NotBlank(),
                'placeholder' => 'payment.form.payment_method.placeholder',
                'choice_attr' => fn (PaymentMethod $paymentMethod) => ['data-offline' => $paymentMethod->isOffline()],
                'attr' => $attributes->toArray(),
            ]
        );

        $builder->add(
            'amount',
            MoneyType::class,
            [
                'currency' => $options['currency'],
                'constraints' => [
                    new Assert\NotBlank(),
                    new Assert\Callback(function (BigNumber $value, ExecutionContextInterface $context): void {
                        if ($value->isZero() || $value->isNegative()) {
                            $context->buildViolation('payment.amount.greater_than_zero')
                                ->setParameter('{{ value }}', (string) $value->toBigDecimal()->toFloat())
                                ->setParameter('{{ compared_value }}', '0')
                                ->addViolation();
                        }
                    }),
                ],
            ]
        );

        if (null !== $options['user']) {
            $attributes = $this->stimulusHelper->createStimulusAttributes();
            $attributes->addTarget(self::STIMULUS_CONTROLLER, 'captureOnline');

            $builder->add('capture_online', CheckboxType::class, ['data' => true, 'row_attr' => $attributes->toArray()]);

            // The office's official receipt is sent once Finance has confirmed the payment, not now.
            if (! $this->singleOffice) {
                $builder->add('send_receipt', CheckboxType::class, ['required' => false, 'label' => 'payment.receipt.form.send.label']);
            }

            $builder->add('reference', null, ['required' => false]);
            $builder->add('notes', TextareaType::class, ['required' => false]);

            // In this office money taken by hand is recorded only with its proof.
            if ($this->singleOffice && null !== $this->proofs) {
                $this->addProof($builder, $this->proofs);
            }
        }
    }

    /**
     * @param FormBuilderInterface<mixed> $builder
     */
    private function addProof(FormBuilderInterface $builder, PaymentProofs $proofs): void
    {
        $builder->add('proof', FileType::class, [
            'label' => 'payment.proof.label',
            'required' => false,
            'attr' => ['accept' => 'application/pdf,image/jpeg,image/png,image/webp'],
            'constraints' => $proofs->constraints(),
        ]);
        $builder->add('proof_matches', CheckboxType::class, ['label' => 'payment.proof.matches', 'required' => false]);

        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event): void {
            $form = $event->getForm();
            $method = $form->get('payment_method')->getData();

            // Credit is money already recorded, and a gateway brings its own proof.
            if (! $method instanceof PaymentMethod || 'credit' === $method->getGatewayName() || (! $method->isOffline() && filter_var($form->get('capture_online')->getData(), FILTER_VALIDATE_BOOLEAN))) {
                return;
            }

            if (null === $form->get('proof')->getData()) {
                $form->get('proof')->addError(new FormError($this->translator?->trans('payment.proof.required', [], 'validators') ?? 'payment.proof.required'));
            }

            if (! filter_var($form->get('proof_matches')->getData(), FILTER_VALIDATE_BOOLEAN)) {
                $form->get('proof_matches')->addError(new FormError($this->translator?->trans('payment.proof.must_match', [], 'validators') ?? 'payment.proof.must_match'));
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $attributes = $this->stimulusHelper->createStimulusAttributes();
        $attributes->addController(self::STIMULUS_CONTROLLER);

        $resolver->setRequired(['user', 'preferred_choices']);
        $resolver->setDefault('currency', null);
        $resolver->setDefault('attr', $attributes->toArray());
        $resolver->setAllowedTypes('currency', ['null', Currency::class]);
    }

    #[Override]
    public function getBlockPrefix(): string
    {
        return 'payment';
    }
}
