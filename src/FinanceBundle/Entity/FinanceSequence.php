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

namespace SolidInvoice\FinanceBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use SolidInvoice\CoreBundle\Traits\Entity\CompanyAware;
use SolidInvoice\FinanceBundle\Repository\FinanceSequenceRepository;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantAwareInterface;
use Symfony\Bridge\Doctrine\IdGenerator\UlidGenerator;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Uid\Ulid;

/**
 * A gapless, per-company counter (receipt numbers, reversal numbers, audit sequence).
 * Always read with a pessimistic write lock inside the transaction that uses the number.
 */
#[ORM\Table(name: FinanceSequence::TABLE_NAME)]
#[ORM\Entity(repositoryClass: FinanceSequenceRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_finance_sequence', columns: ['company_id', 'name'])]
class FinanceSequence implements TenantAwareInterface
{
    final public const string TABLE_NAME = 'finance_sequences';

    use CompanyAware;

    #[ORM\Column(name: 'id', type: UlidType::NAME)]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: UlidGenerator::class)]
    private ?Ulid $id = null;

    #[ORM\Column(name: 'name', type: Types::STRING, length: 40)]
    private string $name;

    #[ORM\Column(name: 'last_value', type: Types::BIGINT)]
    private int $lastValue = 0;

    public function __construct(string $name)
    {
        $this->name = $name;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getLastValue(): int
    {
        return $this->lastValue;
    }

    public function advance(): int
    {
        return ++$this->lastValue;
    }
}
