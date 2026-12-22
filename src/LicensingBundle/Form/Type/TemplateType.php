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

use SolidInvoice\LicensingBundle\Enum\DocumentKind;
use SolidInvoice\LicensingBundle\Service\DocumentTemplates;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ColorType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;
use function array_merge;
use function array_values;
use function base64_encode;
use function in_array;
use function str_replace;

/**
 * Everything on a receipt or licence that can be changed. The lengths are what the layout has room for.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class TemplateType extends AbstractType
{
    private const array IMAGES = ['logo_url', 'signature_url'];

    private const array LONG = ['address' => 160, 'body' => 600, 'footer' => 250];

    private const array LENGTHS = ['title' => 32, 'seal_text' => 24, 'tpin' => 20, 'organisation_name' => 40, 'organisation_full_name' => 80, 'ministry_line' => 80, 'email' => 80, 'website' => 80];

    private const array REQUIRED = ['title', 'organisation_name', 'body'];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        foreach (array_merge(...array_values(DocumentTemplates::fields($options['kind']))) as $field) {
            if (in_array($field, self::IMAGES, true)) {
                $this->image($builder, $field, '' !== ($options['data'][$field . '_current'] ?? ''));

                continue;
            }

            $length = self::LONG[$field] ?? self::LENGTHS[$field] ?? 60;
            $label = 'licence.template.field.' . $field;

            match ($field) {
                'show_bank_details' => $builder->add($field, CheckboxType::class, ['label' => $label, 'required' => false]),
                'primary_colour', 'accent_colour' => $builder->add($field, ColorType::class, ['label' => $label, 'html5' => true]),
                default => $builder->add($field, isset(self::LONG[$field]) ? TextareaType::class : TextType::class, [
                    'label' => $label,
                    'required' => in_array($field, self::REQUIRED, true),
                    'attr' => ['maxlength' => $length] + (isset(self::LONG[$field]) ? ['rows' => 'body' === $field ? 7 : 3] : []),
                    'constraints' => [new Assert\Length(max: $length), ...(in_array($field, self::REQUIRED, true) ? [new Assert\NotBlank()] : [])],
                ]),
            };
        }

        $builder->add('everywhere', CheckboxType::class, [
            'label' => 'licence.template.everywhere',
            'help' => 'licence.template.everywhere_help',
            'required' => false,
        ]);
    }

    /**
     * @param FormBuilderInterface<array<string, mixed>|null> $builder
     */
    private function image(FormBuilderInterface $builder, string $field, bool $removable): void
    {
        $builder->add($field, FileType::class, [
            'label' => 'licence.template.field.' . $field,
            'help' => 'licence.template.image_help',
            'required' => false,
            'attr' => ['accept' => 'image/png,image/jpeg'],
            // As high as the room for it, so a wider one would run into what is next to it.
            'constraints' => new Assert\Image(maxSize: '500k', mimeTypes: ['image/png', 'image/jpeg'], maxWidth: 3000, maxRatio: 4.5, detectCorrupted: true),
        ]);

        if ($removable) {
            $builder->add($field . '_remove', CheckboxType::class, ['label' => 'licence.template.remove.' . $field, 'required' => false]);
        }
    }

    /**
     * What to start the form with.
     *
     * @param array<string, string> $settings
     *
     * @return array<string, mixed>
     */
    public static function fromSettings(array $settings): array
    {
        $data = ['show_bank_details' => '1' === $settings['show_bank_details']] + $settings;

        foreach (self::IMAGES as $image) {
            // An image that is not replaced stays; the browser only ever sends a new one.
            $data[$image . '_current'] = $settings[$image];
            $data[$image] = null;
        }

        return $data;
    }

    /**
     * What was filled in, as template settings.
     *
     * @param array<string, mixed>  $data
     * @param array<string, string> $before
     *
     * @return array<string, string>
     */
    public static function toSettings(DocumentKind $kind, array $data, array $before): array
    {
        $settings = $before;

        foreach (array_merge(...array_values(DocumentTemplates::fields($kind))) as $field) {
            $value = $data[$field] ?? '';

            $settings[$field] = match (true) {
                $value instanceof UploadedFile => 'data:' . $value->getMimeType() . ';base64,' . base64_encode($value->getContent()),
                in_array($field, self::IMAGES, true) => (bool) ($data[$field . '_remove'] ?? false) ? '' : $before[$field],
                'show_bank_details' === $field => (bool) $value ? '1' : '0',
                default => str_replace("\r\n", "\n", (string) $value),
            };
        }

        return $settings;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('kind');
        $resolver->setAllowedTypes('kind', DocumentKind::class);
    }

    public function getBlockPrefix(): string
    {
        return 'template';
    }
}
