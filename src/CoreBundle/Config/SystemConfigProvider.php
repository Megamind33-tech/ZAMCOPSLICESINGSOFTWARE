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

namespace SolidInvoice\CoreBundle\Config;

use SolidInvoice\CoreBundle\Branding\BrandImage;
use SolidInvoice\CoreBundle\Form\Type\CompanyNameSettingType;
use SolidInvoice\CoreBundle\Form\Type\ImageUploadType;
use SolidInvoice\CoreBundle\Form\Type\InvoiceTemplateType;
use SolidInvoice\CoreBundle\Templates\BillingTemplateRegistry;
use SolidInvoice\CoreBundle\Templates\BillingTemplateResolver;
use SolidInvoice\MoneyBundle\Form\Type\CurrencyType;
use SolidInvoice\SettingsBundle\Config\ProviderInterface;
use SolidInvoice\SettingsBundle\DTO\Config;
use SolidInvoice\SettingsBundle\Form\Type\AddressType;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\TextType;

/**
 * @see \SolidInvoice\CoreBundle\Tests\Config\SystemConfigProviderTest
 */
final class SystemConfigProvider implements ProviderInterface
{
    private const array OFFICE = [
        'address' => '{"street1":"Anchor House, 3rd Floor, Cairo Road","street2":"P.O. Box 51259","city":"Lusaka","state":null,"zip":null,"country":"ZM"}',
        'email' => 'info@zamcops.org',
        'phone_number' => '+260 211 229270',
    ];

    public function __construct(
        #[Autowire(env: 'bool:SOLIDINVOICE_SINGLE_OFFICE')]
        private readonly bool $singleOffice = false,
    ) {
    }

    /**
     * @return Config[]
     */
    public function provide(array $data): array
    {
        $office = $this->singleOffice ? self::OFFICE : [];

        return [
            new Config('system/company/logo', 'png|' . BrandImage::Logo->base64(), null, ImageUploadType::class),
            new Config('system/company/company_name', $data['company_name'] ?? null, null, CompanyNameSettingType::class),
            new Config('system/company/contact_details/address', $office['address'] ?? null, null, AddressType::class),
            new Config('system/company/contact_details/email', $office['email'] ?? null, null, EmailType::class),
            new Config('system/company/contact_details/phone_number', $office['phone_number'] ?? null, null, TextType::class),
            new Config('system/company/currency', $data['currency'] ?? null, null, CurrencyType::class),
            new Config(
                BillingTemplateResolver::TEMPLATE_SETTING_KEY,
                BillingTemplateRegistry::DEFAULT_SLUG,
                'settings.description.design.template',
                InvoiceTemplateType::class,
                ['feature_gated' => 'custom_templates'],
            ),
        ];
    }
}
