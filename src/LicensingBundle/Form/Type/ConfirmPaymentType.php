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

use SolidInvoice\FinanceBundle\Enum\VerificationMethod;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * @extends AbstractType<array<string, mixed>>
 */
final class ConfirmPaymentType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('method', ChoiceType::class, [
            'label' => 'licence.payment.method',
            // Only the gateway itself can say that the gateway confirmed a payment.
            'choices' => [
                'licence.payment.bank_statement' => VerificationMethod::BankStatement,
                'licence.payment.manual_evidence' => VerificationMethod::ManualEvidence,
            ],
            'expanded' => true,
            'constraints' => new Assert\NotNull(),
        ]);

        $builder->add('evidence', TextType::class, [
            'label' => 'licence.payment.evidence',
            'help' => 'licence.payment.evidence_help',
            'attr' => ['maxlength' => 190],
            'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 190)],
        ]);
    }
}
