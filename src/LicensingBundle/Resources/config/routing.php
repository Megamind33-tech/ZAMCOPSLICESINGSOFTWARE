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

use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\LicensingBundle\Action\AdvanceApplication;
use SolidInvoice\LicensingBundle\Action\AdvanceChain;
use SolidInvoice\LicensingBundle\Action\AdvancePayment;
use SolidInvoice\LicensingBundle\Action\ConfirmPayment;
use SolidInvoice\LicensingBundle\Action\DecideReversal;
use SolidInvoice\LicensingBundle\Action\DirectInvoice;
use SolidInvoice\LicensingBundle\Action\DownloadDocument;
use SolidInvoice\LicensingBundle\Action\EditLicenceType;
use SolidInvoice\LicensingBundle\Action\EditTemplate;
use SolidInvoice\LicensingBundle\Action\EmailClient;
use SolidInvoice\LicensingBundle\Action\IncomeReportPage;
use SolidInvoice\LicensingBundle\Action\LicenseInvoice;
use SolidInvoice\LicensingBundle\Action\ListChains;
use SolidInvoice\LicensingBundle\Action\ListRecords;
use SolidInvoice\LicensingBundle\Action\ManageStaff;
use SolidInvoice\LicensingBundle\Action\NewApplication;
use SolidInvoice\LicensingBundle\Action\OfficerPage;
use SolidInvoice\LicensingBundle\Action\OpenDocument;
use SolidInvoice\LicensingBundle\Action\OpenStatement;
use SolidInvoice\LicensingBundle\Action\RecordPayment;
use SolidInvoice\LicensingBundle\Action\RevokeLicence;
use SolidInvoice\LicensingBundle\Action\ServeFont;
use SolidInvoice\LicensingBundle\Action\SetPriceIndex;
use SolidInvoice\LicensingBundle\Action\ShopTemplate;
use SolidInvoice\LicensingBundle\Action\VerifyDocument;
use SolidInvoice\LicensingBundle\Action\ViewApplication;
use SolidInvoice\LicensingBundle\Action\ViewChain;
use SolidInvoice\LicensingBundle\Action\ViewEstimate;
use SolidInvoice\LicensingBundle\Action\ViewLicence;
use SolidInvoice\LicensingBundle\Action\ViewPaymentProof;
use SolidInvoice\LicensingBundle\Action\ViewStatement;
use SolidInvoice\LicensingBundle\Action\WhatsAppClient;
use SolidInvoice\LicensingBundle\Enum\DocumentKind;
use SolidInvoice\LicensingBundle\Message\SendToClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Component\Routing\Requirement\EnumRequirement;

return static function (RoutingConfigurator $routingConfigurator): void {
    $routingConfigurator
        ->add('_document_verify', '/verify/document/{code}')
        ->controller(VerifyDocument::class)
        ->defaults(['code' => ''])
        ->methods([Request::METHOD_GET]);

    $routingConfigurator
        ->add('_document_download', '/licensing/documents/{id}')
        ->controller(DownloadDocument::class)
        ->methods([Request::METHOD_GET]);

    $routingConfigurator
        ->add('_licensing_email_client', '/licensing/email/{kind}/{id}')
        ->controller(EmailClient::class)
        ->requirements(['kind' => SendToClient::INVOICE . '|' . SendToClient::DOCUMENT . '|' . SendToClient::STATEMENT . '|' . SendToClient::ESTIMATE])
        ->methods([Request::METHOD_POST]);

    $routingConfigurator
        ->add('_licensing_whatsapp_client', '/licensing/whatsapp/{kind}/{id}')
        ->controller(WhatsAppClient::class)
        ->requirements(['kind' => SendToClient::INVOICE . '|' . SendToClient::DOCUMENT . '|' . SendToClient::STATEMENT])
        ->methods([Request::METHOD_POST]);

    $routingConfigurator
        ->add('_statement_open', '/document/statement/{id}/{from}/{until}')
        ->controller(OpenStatement::class)
        ->requirements(['from' => '20\d\d-\d\d-\d\d', 'until' => '20\d\d-\d\d-\d\d'])
        ->methods([Request::METHOD_GET]);

    $routingConfigurator
        ->add('_licensing_statement', '/licensing/statements/{id}/{from}/{until}.{format}')
        ->controller(ViewStatement::class)
        ->defaults(['from' => null, 'until' => null, 'format' => 'html'])
        ->requirements(['from' => '20\d\d-\d\d-\d\d', 'until' => '20\d\d-\d\d-\d\d', 'format' => 'html|pdf'])
        ->methods([Request::METHOD_GET]);

    $routingConfigurator
        ->add('_document_open', '/document/{id}')
        ->controller(OpenDocument::class)
        ->methods([Request::METHOD_GET]);

    $routingConfigurator
        ->add('_licensing_applications', '/licensing/applications')
        ->controller(ListRecords::class)
        ->defaults(['grid' => 'licensing_applications_grid', 'title' => 'licence.menu.applications', 'intro' => 'licence.intro.applications', 'create' => '_licensing_application_new', 'createLabel' => 'licence.application.new'])
        ->methods([Request::METHOD_GET]);

    $routingConfigurator
        ->add('_licensing_application_new', '/licensing/applications/new')
        ->controller(NewApplication::class)
        ->methods([Request::METHOD_GET, Request::METHOD_POST]);

    $routingConfigurator
        ->add('_licensing_invoice_new', '/licensing/invoices/new')
        ->controller(DirectInvoice::class)
        ->methods([Request::METHOD_GET, Request::METHOD_POST]);

    $routingConfigurator
        ->add('_licensing_invoice_licence', '/licensing/invoices/{id}/licence')
        ->controller(LicenseInvoice::class)
        ->methods([Request::METHOD_GET, Request::METHOD_POST]);

    $routingConfigurator
        ->add('_licensing_application_view', '/licensing/applications/{id}')
        ->controller(ViewApplication::class)
        ->methods([Request::METHOD_GET, Request::METHOD_POST]);

    $routingConfigurator
        ->add('_licensing_estimate', '/licensing/applications/{id}/estimate.pdf')
        ->controller(ViewEstimate::class)
        ->methods([Request::METHOD_GET]);

    $routingConfigurator
        ->add('_licensing_application_step', '/licensing/applications/{id}/{step}')
        ->controller(AdvanceApplication::class)
        ->methods([Request::METHOD_POST]);

    $routingConfigurator
        ->add('_licensing_chains', '/licensing/chains')
        ->controller(ListChains::class)
        ->methods([Request::METHOD_GET, Request::METHOD_POST]);

    $routingConfigurator
        ->add('_licensing_shop_template', '/licensing/chains/shops.xlsx')
        ->controller(ShopTemplate::class)
        ->methods([Request::METHOD_GET]);

    $routingConfigurator
        ->add('_licensing_chain_view', '/licensing/chains/{id}')
        ->controller(ViewChain::class)
        ->methods([Request::METHOD_GET, Request::METHOD_POST]);

    $routingConfigurator
        ->add('_licensing_chain_step', '/licensing/chains/{id}/{step}')
        ->controller(AdvanceChain::class)
        ->requirements(['step' => 'invoice|leave'])
        ->methods([Request::METHOD_POST]);

    $routingConfigurator
        ->add('_licensing_licences', '/licensing/licences')
        ->controller(ListRecords::class)
        ->defaults(['grid' => 'licensing_licences_grid', 'title' => 'licence.menu.licences', 'intro' => 'licence.intro.licences'])
        ->methods([Request::METHOD_GET]);

    $routingConfigurator
        ->add('_licensing_licence_view', '/licensing/licences/{id}')
        ->controller(ViewLicence::class)
        ->methods([Request::METHOD_GET]);

    $routingConfigurator
        ->add('_licensing_licence_revoke', '/licensing/licences/{id}/revoke')
        ->controller(RevokeLicence::class)
        ->methods([Request::METHOD_POST]);

    $routingConfigurator
        ->add('_licensing_payments', '/licensing/payments')
        ->controller(ListRecords::class)
        ->defaults(['grid' => 'licensing_payments_grid', 'title' => 'licence.menu.payments', 'intro' => 'licence.intro.payments', 'create' => '_licensing_payment_new', 'createRole' => StaffRole::Finance->value, 'createLabel' => 'licence.record_payment.title'])
        ->methods([Request::METHOD_GET]);

    $routingConfigurator
        ->add('_licensing_payment_proof', '/licensing/payments/{id}/proof')
        ->controller(ViewPaymentProof::class)
        ->methods([Request::METHOD_GET]);

    $routingConfigurator
        ->add('_licensing_payment_new', '/licensing/payments/new')
        ->controller(RecordPayment::class)
        ->methods([Request::METHOD_GET, Request::METHOD_POST]);

    $routingConfigurator
        ->add('_licensing_payment_step', '/licensing/payments/{id}/{step}')
        ->controller(AdvancePayment::class)
        ->requirements(['step' => 'allocate|receipt|reverse'])
        ->methods([Request::METHOD_POST]);

    $routingConfigurator
        ->add('_licensing_reversals', '/licensing/reversals')
        ->controller(ListRecords::class)
        ->defaults(['grid' => 'licensing_reversals_grid', 'title' => 'licence.menu.reversals', 'intro' => 'licence.intro.reversals'])
        ->methods([Request::METHOD_GET]);

    $routingConfigurator
        ->add('_licensing_reversal_decide', '/licensing/reversals/{id}/{decision}')
        ->controller(DecideReversal::class)
        ->requirements(['decision' => 'approve|refuse'])
        ->methods([Request::METHOD_POST]);

    $routingConfigurator
        ->add('_licensing_payment_view', '/licensing/payments/{id}')
        ->controller(ConfirmPayment::class)
        ->methods([Request::METHOD_GET, Request::METHOD_POST]);

    $routingConfigurator
        ->add('_licensing_documents', '/licensing/documents')
        ->controller(ListRecords::class)
        ->defaults(['grid' => 'licensing_documents_grid', 'title' => 'licence.menu.documents', 'intro' => 'licence.intro.documents'])
        ->methods([Request::METHOD_GET]);

    $routingConfigurator
        ->add('_licensing_types', '/licensing/types')
        ->controller(ListRecords::class)
        ->defaults(['grid' => 'licensing_types_grid', 'title' => 'licence.menu.types', 'intro' => 'licence.intro.types', 'create' => '_licensing_type_add', 'createRole' => 'STAFF_CHIEF_LICENSING_OFFICER', 'createLabel' => 'licence.type.new'])
        ->methods([Request::METHOD_GET]);

    $routingConfigurator
        ->add('_licensing_type_add', '/licensing/types/new')
        ->controller(EditLicenceType::class)
        ->methods([Request::METHOD_GET, Request::METHOD_POST]);

    $routingConfigurator
        ->add('_licensing_price_index', '/licensing/types/price-index')
        ->controller(SetPriceIndex::class)
        ->methods([Request::METHOD_POST]);

    $routingConfigurator
        ->add('_licensing_type_edit', '/licensing/types/{id}')
        ->controller(EditLicenceType::class)
        ->methods([Request::METHOD_GET, Request::METHOD_POST]);

    $routingConfigurator
        ->add('_licensing_templates', '/licensing/templates/{kind}')
        ->controller(EditTemplate::class)
        ->defaults(['kind' => DocumentKind::Licence->value])
        ->requirements(['kind' => new EnumRequirement(DocumentKind::class)])
        ->methods([Request::METHOD_GET, Request::METHOD_POST]);

    $routingConfigurator
        ->add('_licensing_template_preview', '/licensing/templates/{kind}/preview')
        ->controller(EditTemplate::class)
        ->defaults(['preview' => true])
        ->requirements(['kind' => new EnumRequirement(DocumentKind::class)])
        ->methods([Request::METHOD_POST]);

    $routingConfigurator
        ->add('_licensing_font', '/licensing/fonts/{file}')
        ->controller(ServeFont::class)
        ->methods([Request::METHOD_GET]);

    $routingConfigurator
        ->add('_licensing_income', '/licensing/income/{month}.{format}')
        ->controller(IncomeReportPage::class)
        ->defaults(['month' => null, 'format' => 'html'])
        ->requirements(['month' => '20\d\d-(0[1-9]|1[0-2])', 'format' => 'html|csv|pdf'])
        ->methods([Request::METHOD_GET]);

    $routingConfigurator
        ->add('_licensing_officers', '/licensing/officers/{officer}')
        ->controller(OfficerPage::class)
        ->defaults(['officer' => null])
        ->methods([Request::METHOD_GET, Request::METHOD_POST]);

    $routingConfigurator
        ->add('_licensing_staff', '/licensing/staff')
        ->controller(ManageStaff::class)
        ->methods([Request::METHOD_GET]);

    $routingConfigurator
        ->add('_licensing_staff_save', '/licensing/staff/{id}')
        ->controller(ManageStaff::class)
        ->methods([Request::METHOD_POST]);
};
