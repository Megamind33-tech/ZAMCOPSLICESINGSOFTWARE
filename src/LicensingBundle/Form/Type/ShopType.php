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

use SolidInvoice\LicensingBundle\Service\ClientWhatsApp;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\TelType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use function is_string;

/**
 * A new shop of a chain, with the manager who receives its papers.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class ShopType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $length = new Assert\Length(max: 125);
        $builder->add('name', TextType::class, ['label' => 'licence.chain.shop_name', 'help' => 'licence.chain.shop_name_help', 'constraints' => [new Assert\NotBlank(normalizer: 'trim'), $length]]);
        $builder->add('street', TextType::class, ['label' => 'licence.chain.street', 'required' => false, 'constraints' => $length]);
        $builder->add('city', TextType::class, ['label' => 'licence.chain.city', 'required' => false, 'constraints' => $length]);
        $builder->add('first_name', TextType::class, ['label' => 'licence.chain.manager_first_name', 'constraints' => [new Assert\NotBlank(normalizer: 'trim'), $length]]);
        $builder->add('last_name', TextType::class, ['label' => 'licence.chain.manager_last_name', 'required' => false, 'constraints' => $length]);
        $builder->add('email', EmailType::class, ['label' => 'licence.chain.manager_email', 'help' => 'licence.chain.manager_email_help', 'constraints' => [new Assert\NotBlank(), new Assert\Email(mode: Assert\Email::VALIDATION_MODE_STRICT)]]);
        $builder->add('mobile', TelType::class, ['label' => 'licence.chain.manager_mobile', 'required' => false, 'constraints' => new Assert\Callback(static function (mixed $value, ExecutionContextInterface $context): void {
            if (is_string($value) && null === ClientWhatsApp::normalise($value)) {
                $context->addViolation('licence.chain.mobile_invalid');
            }
        })]);
    }
}
