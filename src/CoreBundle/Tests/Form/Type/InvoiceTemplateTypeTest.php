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

namespace SolidInvoice\CoreBundle\Tests\Form\Type;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SolidInvoice\CoreBundle\Form\Type\InvoiceTemplateType;
use SolidInvoice\CoreBundle\Templates\BillingDocumentType;
use SolidInvoice\CoreBundle\Templates\BillingTemplateRegistry;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Form\Forms;
use Symfony\Component\Form\PreloadedExtension;
use Symfony\Component\Translation\IdentityTranslator;
use function dirname;
use function sprintf;
use function sys_get_temp_dir;
use function uniqid;

#[CoversClass(InvoiceTemplateType::class)]
final class InvoiceTemplateTypeTest extends TestCase
{
    private string $invoiceDir;

    private Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->invoiceDir = sys_get_temp_dir() . '/' . uniqid('invoice_template_type_', true) . '/invoice';

        foreach (['sleek', 'bold'] as $slug) {
            foreach (['pdf', 'email', 'preview'] as $channel) {
                $this->filesystem->dumpFile(sprintf('%s/%s/%s.html.twig', $this->invoiceDir, $slug, $channel), $slug);
            }
        }
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove(dirname($this->invoiceDir));
    }

    public function testEveryDesignCanBePicked(): void
    {
        $type = new InvoiceTemplateType(
            new BillingTemplateRegistry([BillingDocumentType::Invoice->value => $this->invoiceDir]),
            new IdentityTranslator(),
        );
        $view = Forms::createFormFactoryBuilder()
            ->addExtension(new PreloadedExtension([$type], []))
            ->getFormFactory()
            ->create(InvoiceTemplateType::class, BillingTemplateRegistry::DEFAULT_SLUG)
            ->createView();

        self::assertCount(3, $view->children);

        foreach ($view->children as $child) {
            self::assertFalse($child->vars['disabled']);
        }
    }
}
