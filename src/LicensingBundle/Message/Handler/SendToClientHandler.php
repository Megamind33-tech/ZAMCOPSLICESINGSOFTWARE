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

namespace SolidInvoice\LicensingBundle\Message\Handler;

use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\LicensingBundle\Message\SendToClient;
use SolidInvoice\LicensingBundle\Service\ClientMail;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantManager;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

/**
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\ClientMailTest
 */
final readonly class SendToClientHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TenantManager $tenantManager,
        private ClientMail $clientMail,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(SendToClient $message): void
    {
        $this->inOffice($message, fn () => $this->clientMail->send($message));
    }

    /** Only once every try has failed: until then the message may still go out. */
    #[AsEventListener]
    public function onFailure(WorkerMessageFailedEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();

        if ($message instanceof SendToClient && ! $event->willRetry()) {
            $this->inOffice($message, fn () => $this->clientMail->recordFailure($message, 'The mail server did not accept it.'));
        }
    }

    /**
     * @param callable(): void $operation
     */
    private function inOffice(SendToClient $message, callable $operation): void
    {
        $company = $this->entityManager->getRepository(Company::class)->find($message->companyId);

        if ($company instanceof Company) {
            $this->tenantManager->runAs($company, $operation);
        }
    }
}
