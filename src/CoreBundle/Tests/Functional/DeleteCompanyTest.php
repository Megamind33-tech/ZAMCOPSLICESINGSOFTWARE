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

namespace SolidInvoice\CoreBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentFactory;
use SolidInvoice\UserBundle\Test\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

#[Group('functional')]
final class DeleteCompanyTest extends WebTestCase
{
    use EnsureApplicationInstalled;

    public function testACompanyWithFinancialRecordsIsKeptAndTheUserIsTold(): void
    {
        $user = UserFactory::createOne(['companies' => [$this->company]]);
        PaymentFactory::createOne(['status' => PaymentStatus::Captured]);
        $companyId = $this->company->getId();

        self::ensureKernelShutdown();
        $client = self::createClient();
        $client->loginUser($user);

        $form = $client->request(Request::METHOD_GET, '/settings')->filter('#deleteCompanyForm')->form();
        $client->submit($form);

        self::assertResponseRedirects();
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'This company has financial records');
        self::assertNotNull(self::getContainer()->get(EntityManagerInterface::class)->find(Company::class, $companyId));
    }
}
