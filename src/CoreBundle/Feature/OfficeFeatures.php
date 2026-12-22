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

namespace SolidInvoice\CoreBundle\Feature;

use SolidInvoice\InvoiceBundle\Entity\RecurringInvoice;
use SolidInvoice\InvoiceBundle\Entity\RecurringInvoiceLine;
use SolidInvoice\ProductBundle\Entity\Product;
use SolidInvoice\QuoteBundle\Entity\Line as QuoteLine;
use SolidInvoice\QuoteBundle\Entity\Quote;
use SolidInvoice\SaasBundle\Feature\Feature;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use function in_array;

/**
 * The licensing office bills from its tariffs, on invoices raised from licence applications. It has no
 * products, sends no quotes and repeats no invoices, so those parts of the invoicing software are off.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\UnusedFeaturesTest
 */
final readonly class OfficeFeatures
{
    private const array UNUSED = [Feature::Products, Feature::Quotes, Feature::RecurringInvoices];

    private const array RESOURCES = [
        Product::class => Feature::Products,
        Quote::class => Feature::Quotes,
        QuoteLine::class => Feature::Quotes,
        RecurringInvoice::class => Feature::RecurringInvoices,
        RecurringInvoiceLine::class => Feature::RecurringInvoices,
    ];

    public function __construct(
        #[Autowire(env: 'bool:SOLIDINVOICE_SINGLE_OFFICE')]
        private bool $singleOffice,
    ) {
    }

    public function uses(Feature $feature): bool
    {
        return ! $this->singleOffice || ! in_array($feature, self::UNUSED, true);
    }

    public function usesResource(?string $class): bool
    {
        $feature = self::RESOURCES[$class ?? ''] ?? null;

        return ! $feature instanceof Feature || $this->uses($feature);
    }
}
