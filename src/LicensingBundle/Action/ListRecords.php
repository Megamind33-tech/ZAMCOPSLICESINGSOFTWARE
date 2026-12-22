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

namespace SolidInvoice\LicensingBundle\Action;

use Symfony\Bridge\Twig\Attribute\Template;

/**
 * Every licensing list is a data grid; the route says which one.
 */
final readonly class ListRecords
{
    /**
     * @return array{grid: string, title: string, intro: string, create: ?string, createLabel: ?string, createRole: ?string}
     */
    #[Template('@SolidInvoiceLicensing/list.html.twig')]
    public function __invoke(string $grid, string $title, string $intro, ?string $create = null, ?string $createLabel = null, ?string $createRole = null): array
    {
        return ['grid' => $grid, 'title' => $title, 'intro' => $intro, 'create' => $create, 'createLabel' => $createLabel, 'createRole' => $createRole];
    }
}
