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

namespace SolidInvoice\LicensingBundle\Service;

use SolidInvoice\LicensingBundle\Enum\DocumentKind;
use SolidInvoice\PaymentBundle\Repository\PaymentMethodRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Attribute\AsTwigFunction;
use function array_filter;
use function implode;
use function trim;

/**
 * Where a client sends a bank transfer: the account in the template of the receipt, so that all papers name the
 * same one. Clients are not told of it when the payment method for bank transfers is switched off.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\BankTransferTest
 */
final readonly class BankDetails
{
    public const string METHOD = 'bank_transfer';

    public function __construct(
        private DocumentTemplates $templates,
        private PaymentMethodRepository $methods,
        #[Autowire(env: 'bool:SOLIDINVOICE_SINGLE_OFFICE')]
        private bool $singleOffice,
    ) {
    }

    /**
     * @return array<string, string> translation key of the label => value; empty when clients cannot pay this way
     */
    #[AsTwigFunction('bank_details')]
    public function rows(): array
    {
        if (! $this->singleOffice || true !== $this->methods->findOneBy(['gatewayName' => self::METHOD])?->isEnabled()) {
            return [];
        }

        $settings = DocumentTemplates::settingsOf($this->templates->current(DocumentKind::Receipt));

        if ('' === trim($settings['bank_account_number'])) {
            return [];
        }

        return array_filter([
            'bank_transfer.bank' => implode(', ', array_filter([trim($settings['bank_name']), trim($settings['bank_branch'])])),
            'bank_transfer.account_name' => trim($settings['bank_account_name']),
            'bank_transfer.account_number' => trim($settings['bank_account_number']),
            'bank_transfer.branch_code' => trim($settings['bank_branch_code']),
            'bank_transfer.swift' => trim($settings['bank_swift']),
        ]);
    }
}
