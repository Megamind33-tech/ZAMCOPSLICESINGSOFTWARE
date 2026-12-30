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

namespace SolidInvoice\UserBundle\Form\Type;

use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\UserBundle\Entity\UserInvitation;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<UserInvitation>
 */
final class UserInviteType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('email', EmailType::class, ['required' => true]);

        if ($options['may_give_roles']) {
            $builder->add('staffRoles', EnumType::class, [
                'class' => StaffRole::class,
                'choice_label' => static fn (StaffRole $role): string => 'licence.role.' . $role->key(),
                'multiple' => true,
                'expanded' => true,
                'required' => false,
                'label' => false,
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefault('data_class', UserInvitation::class);
        // Only an administrator gives out roles, however the invitation is made.
        $resolver->setDefault('may_give_roles', false);
        $resolver->setAllowedTypes('may_give_roles', 'bool');
    }
}
