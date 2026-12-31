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

use Brick\Math\BigInteger;
use Money\Currency;
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidInvoice\LicensingBundle\Tariff\Question;
use SolidInvoice\LicensingBundle\Tariff\QuestionKind;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\MoneyType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;
use function array_combine;
use function array_filter;
use function array_map;
use function array_values;
use function in_array;
use function is_array;
use function is_string;

/**
 * The questions of one licence type. A question that depends on an earlier answer comes and goes with it.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class TariffAnswersType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var LicenceType $type */
        $type = $options['licence_type'];
        /** @var list<string>|null $only */
        $only = $options['only'];
        $questions = null === $only
            ? $type->getQuestions()
            : array_values(array_filter($type->getQuestions(), static fn (Question $question): bool => in_array($question->key, $only, true)));
        $currency = new Currency($type->getCurrency());

        $build = static function (FormInterface $form, array $answers) use ($type, $questions, $currency): void {
            // All taken out first, so that a question that turns up stands in its own place and not at the end.
            foreach ($questions as $question) {
                $form->remove($question->key);
            }

            foreach ($questions as $question) {
                if ($question->isAsked($answers)) {
                    self::ask($form, $question, $currency, $type);
                }
            }
        };

        $builder->addEventListener(FormEvents::PRE_SET_DATA, static function (FormEvent $event) use ($build, $questions): void {
            $answers = is_array($event->getData()) ? $event->getData() : [];

            foreach ($questions as $question) {
                if (QuestionKind::Money === $question->kind && is_string($answers[$question->key] ?? null)) {
                    $answers[$question->key] = BigInteger::of($answers[$question->key]);
                }

                if (null !== $question->default) {
                    $answers[$question->key] ??= $question->default;
                }
            }

            $event->setData($answers);
            $build($event->getForm(), $answers);
        });

        $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event) use ($build): void {
            $build($event->getForm(), is_array($event->getData()) ? $event->getData() : []);
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('licence_type');
        $resolver->setAllowedTypes('licence_type', LicenceType::class);
        // Answers to questions that are no longer asked may still be posted.
        $resolver->setDefaults(['allow_extra_fields' => true, 'label' => false, 'only' => null]);
        $resolver->setAllowedTypes('only', ['null', 'array']);
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private static function ask(FormInterface $form, Question $question, Currency $currency, LicenceType $type): void
    {
        $options = [
            'label' => 'licence.question.' . $question->key,
            'help' => 'discount' === $question->key ? 'licence.question.discount_help' : null,
            'label_translation_parameters' => ['%unit%' => $type->getUnitLabel()],
            'constraints' => [new Assert\NotNull(message: 'licence.answer.required')],
        ];

        match ($question->kind) {
            QuestionKind::Number => $form->add($question->key, IntegerType::class, [
                ...$options,
                'attr' => ['min' => $question->min, 'max' => $question->max],
                'constraints' => [...$options['constraints'], new Assert\Range(min: $question->min, max: $question->max)],
            ]),
            QuestionKind::Money => $form->add($question->key, MoneyType::class, [...$options, 'currency' => $currency]),
            QuestionKind::Date => $form->add($question->key, DateType::class, [...$options, 'widget' => 'single_text', 'input' => 'string']),
            QuestionKind::YesNo => $form->add($question->key, ChoiceType::class, [...$options, 'expanded' => true, 'choices' => ['label.yes' => true, 'label.no' => false], ...(null === $question->default ? [] : ['empty_data' => $question->default ? '1' : '0'])]),
            QuestionKind::Choice => $form->add($question->key, ChoiceType::class, [
                ...$options,
                'placeholder' => 'licence.answer.choose',
                'choices' => array_combine(array_map(static fn (string $choice): string => 'licence.choice.' . $choice, $question->choices), $question->choices),
            ]),
        };
    }
}
