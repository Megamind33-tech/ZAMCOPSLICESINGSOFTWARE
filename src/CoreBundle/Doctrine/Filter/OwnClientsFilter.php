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

namespace SolidInvoice\CoreBundle\Doctrine\Filter;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query\Filter\SQLFilter;
use Override;
use SolidInvoice\ClientBundle\Entity\Address;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Entity\Contact;
use SolidInvoice\ClientBundle\Entity\Credit;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\FinanceBundle\Entity\PaymentAllocation;
use SolidInvoice\FinanceBundle\Entity\PaymentProof;
use SolidInvoice\FinanceBundle\Entity\PaymentVerification;
use SolidInvoice\FinanceBundle\Entity\Receipt;
use SolidInvoice\FinanceBundle\Entity\Reversal;
use SolidInvoice\FinanceBundle\Entity\ReversalRequest;
use SolidInvoice\FinanceBundle\Entity\ServiceCharge;
use SolidInvoice\FinanceBundle\Enum\ReversalRequestStatus;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Entity\InvoiceReminder;
use SolidInvoice\InvoiceBundle\Entity\Line;
use SolidInvoice\InvoiceBundle\Entity\RecurringInvoice;
use SolidInvoice\LicensingBundle\Entity\Assessment;
use SolidInvoice\LicensingBundle\Entity\Decision;
use SolidInvoice\LicensingBundle\Entity\IssuedDocument;
use SolidInvoice\LicensingBundle\Entity\Licence;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Enum\ApplicationStatus;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\QuoteBundle\Entity\Quote;
use SolidInvoice\TaxBundle\Entity\TaxIdentifier;
use SolidInvoice\UserBundle\Entity\User;
use function array_map;
use function bin2hex;
use function implode;
use function in_array;
use function sprintf;
use function str_contains;
use function strtoupper;

/**
 * Leaves an officer only their own clients, and the records of those clients.
 *
 * Approvers and issuers act on the clients of others. They also get the clients that wait for their step, and
 * those they decided on or issued a licence for.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\OwnClientsTest
 */
final class OwnClientsFilter extends SQLFilter
{
    public const string NAME = 'own_clients';

    /** The way from each record to its client. A record that belongs to a client and is not here is open to all staff. */
    private const array RECORDS = [
        Contact::class => ['client'],
        Address::class => ['client'],
        Credit::class => ['client'],
        TaxIdentifier::class => ['client'],
        Invoice::class => ['client'],
        RecurringInvoice::class => ['client'],
        Quote::class => ['client'],
        Line::class => ['invoice'],
        InvoiceReminder::class => ['invoice'],
        Payment::class => ['client', 'invoice'],
        PaymentVerification::class => ['payment'],
        PaymentAllocation::class => ['payment'],
        Receipt::class => ['payment'],
        Reversal::class => ['payment'],
        ReversalRequest::class => ['payment'],
        ServiceCharge::class => ['payment'],
        PaymentProof::class => ['payment'],
        LicenceApplication::class => ['client'],
        Assessment::class => ['application'],
        Decision::class => ['application'],
        Licence::class => ['client'],
        IssuedDocument::class => ['licence', 'receipt'],
    ];

    private ?EntityManagerInterface $entityManager = null;

    /**
     * @param list<StaffRole> $roles
     */
    public static function enableFor(EntityManagerInterface $entityManager, User $user, array $roles): void
    {
        $filter = $entityManager->getFilters()->enable(self::NAME);
        \assert($filter instanceof self);
        $filter->entityManager = $entityManager;

        // Doctrine keeps the finished SQL of a query. The parameters tell one person's from another's.
        $filter->setParameter('officer', strtoupper(bin2hex($user->getId()->toBinary())));
        $filter->setParameter('actor', $user->getId()->toBase58());
        $filter->setParameter('steps', implode(',', array_map(static fn (StaffRole $role): string => $role->value, array_filter($roles, static fn (StaffRole $role): bool => in_array($role, [StaffRole::Approver, StaffRole::Issuer], true)))));
    }

    /**
     * Runs something that has to know all records, such as the next number or whether a name is taken.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public static function without(EntityManagerInterface $entityManager, callable $callback): mixed
    {
        $filters = $entityManager->getFilters();

        if (! $filters->has(self::NAME) || ! $filters->isEnabled(self::NAME)) {
            return $callback();
        }

        $filters->suspend(self::NAME);

        try {
            return $callback();
        } finally {
            $filters->restore(self::NAME);
        }
    }

    /**
     * @param ClassMetadata<object> $targetEntity
     */
    #[Override]
    public function addFilterConstraint(ClassMetadata $targetEntity, string $targetTableAlias): string
    {
        if (! $this->entityManager instanceof EntityManagerInterface) {
            return '';
        }

        if (Client::class === $targetEntity->name) {
            return sprintf('%s.id IN (%s)', $targetTableAlias, $this->clients());
        }

        return $this->constraint($targetEntity, $targetTableAlias . '.');
    }

    /**
     * @param ClassMetadata<object> $entity
     */
    private function constraint(ClassMetadata $entity, string $prefix): string
    {
        $ways = [];

        foreach (self::RECORDS[$entity->rootEntityName] ?? [] as $association) {
            $column = $prefix . $entity->getSingleAssociationJoinColumnName($association);
            $target = $entity->getAssociationTargetClass($association);
            $ways[] = sprintf('%s IN (%s)', $column, Client::class === $target ? $this->clients() : $this->records($target));

            // The tax numbers of the office itself
            if (TaxIdentifier::class === $entity->rootEntityName) {
                $ways[] = $column . ' IS NULL';
            }
        }

        return [] === $ways ? '' : '(' . implode(' OR ', $ways) . ')';
    }

    /**
     * @param class-string $class
     */
    private function records(string $class): string
    {
        \assert($this->entityManager instanceof EntityManagerInterface);
        $metadata = $this->entityManager->getClassMetadata($class);

        return sprintf('SELECT id FROM %s WHERE %s', $metadata->getTableName(), $this->constraint($metadata, ''));
    }

    private function clients(): string
    {
        $steps = $this->getParameter('steps');
        $others = [];

        if (str_contains($steps, StaffRole::Approver->value)) {
            $others[] = $this->waiting(ApplicationStatus::Assessed);
            $others[] = sprintf('SELECT a.client_id FROM %s a INNER JOIN %s d ON d.application_id = a.id WHERE d.decided_by_id = %s', LicenceApplication::TABLE_NAME, Decision::TABLE_NAME, $this->getParameter('actor'));
            $others[] = sprintf("SELECT p.client FROM %s p INNER JOIN %s r ON r.payment_id = p.id WHERE p.client IS NOT NULL AND r.status = '%s'", Payment::TABLE_NAME, ReversalRequest::TABLE_NAME, ReversalRequestStatus::Pending->value);
        }

        if (str_contains($steps, StaffRole::Issuer->value)) {
            $others[] = $this->waiting(ApplicationStatus::Approved);
            $others[] = sprintf('SELECT client_id FROM %s WHERE issued_by_id = %s', Licence::TABLE_NAME, $this->getParameter('actor'));
        }

        // With a shop comes the head office that pays for it.
        if ([] !== $others) {
            $others[] = sprintf('SELECT chain_id FROM %s WHERE chain_id IS NOT NULL AND id IN (%s)', Client::TABLE_NAME, implode(' UNION ', $others));
        }

        return implode(' UNION ', [sprintf('SELECT id FROM %s WHERE %s', Client::TABLE_NAME, $this->isOfficer()), ...$others]);
    }

    private function waiting(ApplicationStatus $status): string
    {
        return sprintf("SELECT client_id FROM %s WHERE status = '%s'", LicenceApplication::TABLE_NAME, $status->value);
    }

    /**
     * As the platform's own tenant filter compares an id, for the same reasons.
     */
    private function isOfficer(): string
    {
        $platform = $this->getConnection()->getDatabasePlatform();

        return sprintf(match (true) {
            $platform instanceof PostgreSQLPlatform => 'officer_id = %s',
            $platform instanceof AbstractMySQLPlatform => 'officer_id = UNHEX(%s)',
            default => 'HEX(officer_id) = %s',
        }, $this->getParameter('officer'));
    }
}
