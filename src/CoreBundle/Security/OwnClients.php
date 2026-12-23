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

namespace SolidInvoice\CoreBundle\Security;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\CoreBundle\Doctrine\Filter\OwnClientsFilter;
use SolidInvoice\CoreBundle\Entity\CompanyUser;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\UserBundle\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\Security\Core\Authorization\Voter\AuthenticatedVoter;
use Symfony\Component\Security\Http\AccessMapInterface;
use function array_any;
use function array_merge;
use function array_values;

/**
 * In this office an officer works with their own clients only. Whoever may see the income sees all of them.
 * An officer who registers a client looks after it, until management gives it to somebody else.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\OwnClientsTest
 */
#[AsDoctrineListener(event: Events::prePersist)]
final readonly class OwnClients
{
    public function __construct(
        private Security $security,
        private EntityManagerInterface $entityManager,
        #[Autowire(service: 'security.access_map')]
        private AccessMapInterface $accessMap,
        #[Autowire(env: 'bool:SOLIDINVOICE_SINGLE_OFFICE')]
        private bool $singleOffice,
    ) {
    }

    // After the firewall (8), which knows who it is, and before the API loads its record (4).
    #[AsEventListener(priority: 6)]
    public function limit(RequestEvent $event): void
    {
        if (! $event->isMainRequest()) {
            return;
        }

        $this->stop();
        $user = $this->security->getUser();

        // What anybody can open without signing in stays the same for staff.
        if ($user instanceof User && ! $this->isPublic($event->getRequest()) && ! $this->seesAll($user)) {
            OwnClientsFilter::enableFor($this->entityManager, $user, $this->roles($user));
        }
    }

    #[AsEventListener(event: TerminateEvent::class)]
    public function stop(): void
    {
        if ($this->entityManager->getFilters()->isEnabled(OwnClientsFilter::NAME)) {
            $this->entityManager->getFilters()->disable(OwnClientsFilter::NAME);
        }
    }

    public function prePersist(PrePersistEventArgs $event): void
    {
        $client = $event->getObject();
        $user = $this->security->getUser();

        if ($client instanceof Client && null === $client->getOfficerId() && $user instanceof User && ! $this->seesAll($user)) {
            $client->setOfficerId($user->getId());
        }
    }

    public function seesAll(User $user): bool
    {
        return ! $this->singleOffice || array_any($this->roles($user), static fn (StaffRole $role): bool => \in_array($role, IncomeVoter::ROLES, true));
    }

    public function looksAfter(User $user, Client $client): bool
    {
        return $this->seesAll($user) || $user->getId()->equals($client->getOfficerId());
    }

    /**
     * Not from the role voter: that one says no until a company is chosen, which is later in the first request.
     *
     * @return list<StaffRole>
     */
    private function roles(User $user): array
    {
        return array_values(array_merge(...array_map(
            static fn (CompanyUser $membership): array => $membership->getStaffRoles(),
            $this->entityManager->getRepository(CompanyUser::class)->findBy(['user' => $user->getId()]),
        )));
    }

    private function isPublic(Request $request): bool
    {
        return 'main' === $this->security->getFirewallConfig($request)?->getName()
            && [AuthenticatedVoter::PUBLIC_ACCESS] === $this->accessMap->getPatterns($request)[0];
    }
}
