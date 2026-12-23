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

use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Repository\ClientRepository;
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\FinanceBundle\Service\AuditTrail;
use SolidInvoice\FinanceBundle\Service\FinanceTransaction;
use SolidInvoice\LicensingBundle\Exception\LicensingException;
use SolidInvoice\LicensingBundle\Report\OfficerCollections;
use SolidInvoice\UserBundle\Entity\User;
use SolidWorx\Platform\PlatformBundle\Model\UserInterface;
use Symfony\Component\Uid\Ulid;
use function trim;

/**
 * Which officer looks after a client, with a record of every change.
 */
final readonly class ClientOfficers
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClientRepository $clients,
        private StaffRoles $staff,
        private FinanceTransaction $transaction,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @return array<string, string> the names of everyone on the staff, by id
     */
    public function names(): array
    {
        $names = [];

        foreach ($this->staff->members() as $member) {
            $names[$member->getUser()->getId()->toBase58()] = self::name($member->getUser());
        }

        return $names;
    }

    /**
     * @param list<string> $clientIds
     * @param string $officer the id of a member of staff, or {@see OfficerCollections::NOBODY}
     */
    public function give(array $clientIds, string $officer, Actor $by): void
    {
        $names = $this->names();

        if (OfficerCollections::NOBODY !== $officer && ! isset($names[$officer])) {
            throw LicensingException::because('That person is not a member of this company.');
        }

        if ([] === $clientIds) {
            throw LicensingException::because('Choose at least one client.');
        }

        $this->transaction->run(function () use ($clientIds, $officer, $names, $by): void {
            foreach ($clientIds as $id) {
                $client = Ulid::isValid($id, Ulid::FORMAT_BASE_58) ? $this->clients->findIncludingArchived(Ulid::fromBase58($id)) : null;

                if (! $client instanceof Client) {
                    throw LicensingException::because('That client does not exist.');
                }

                $before = $client->getOfficerId()?->toBase58() ?? OfficerCollections::NOBODY;

                if ($before === $officer) {
                    continue;
                }

                $client->setOfficerId(OfficerCollections::NOBODY === $officer ? null : Ulid::fromBase58($officer));
                $this->entityManager->flush();
                $this->audit->record('client.officer_changed', 'Client', $id, $by, [
                    'client' => (string) $client->getName(),
                    'before' => $names[$before] ?? $before,
                    'after' => $names[$officer] ?? $officer,
                ]);
            }
        });
    }

    private static function name(UserInterface $user): string
    {
        $name = $user instanceof User ? trim($user->getFirstName() . ' ' . $user->getLastName()) : '';

        return '' === $name ? (string) $user->getEmail() : $name;
    }
}
