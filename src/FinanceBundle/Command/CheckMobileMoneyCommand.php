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

namespace SolidInvoice\FinanceBundle\Command;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\FinanceBundle\Lenco\LencoException;
use SolidInvoice\FinanceBundle\Lenco\MobileMoney;
use SolidInvoice\FinanceBundle\Lenco\ServiceCharges;
use SolidWorx\Platform\PlatformBundle\Console\Command;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Scheduler\Attribute\AsCronTask;
use function count;
use function sprintf;

/**
 * Notifications get lost and browsers get closed, so Lenco is also asked at regular times.
 *
 * @see \SolidInvoice\FinanceBundle\Tests\Functional\MobileMoneyTest
 */
#[AsCommand(
    name: 'zamcops:mobile-money:check',
    description: 'Ask Lenco about unfinished mobile money payments and send the service charges',
)]
#[AsCronTask('*/10 * * * *', schedule: 'check_mobile_money')]
final class CheckMobileMoneyCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TenantManager $tenantManager,
        private readonly MobileMoney $mobileMoney,
        private readonly ServiceCharges $serviceCharges,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function handle(): int
    {
        $checked = 0;

        foreach ($this->entityManager->getRepository(Company::class)->findAll() as $company) {
            $checked += $this->tenantManager->runAs($company, $this->check(...));
        }

        $this->io->success(sprintf('Checked %d mobile money payment(s).', $checked));

        return self::SUCCESS;
    }

    private function check(): int
    {
        $payments = $this->mobileMoney->unfinished();

        foreach ($payments as $payment) {
            try {
                $this->mobileMoney->refresh($payment);
            } catch (LencoException $e) {
                $this->logger->warning('Lenco could not be asked about a payment.', ['payment' => $payment->getReference(), 'exception' => $e]);
            }
        }

        // After the payments: one confirmed just now has its charge sent in the same round.
        $this->serviceCharges->sendDue();

        return count($payments);
    }
}
