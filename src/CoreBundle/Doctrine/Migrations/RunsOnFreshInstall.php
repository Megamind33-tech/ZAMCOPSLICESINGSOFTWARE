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

namespace SolidInvoice\CoreBundle\Doctrine\Migrations;

/**
 * A migration whose `postUp()` creates something the ORM metadata cannot describe, such as a
 * trigger. A fresh install builds its schema from that metadata and runs no migration, so the
 * installer calls `postUp()` of these. It must be safe to run twice and must not need data.
 */
interface RunsOnFreshInstall
{
}
