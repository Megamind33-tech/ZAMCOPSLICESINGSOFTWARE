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

/**
 * Marker for financial records that can be inserted but never updated or deleted.
 * Enforced by ImmutableRecordSubscriber and, on PostgreSQL, by database triggers.
 */
interface ImmutableRecord
{
}
