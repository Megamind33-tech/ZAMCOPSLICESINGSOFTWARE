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

namespace SolidInvoice\InstallBundle\Tests\Step;

use PHPUnit\Framework\Attributes\CoversClass;
use SolidInvoice\InstallBundle\DTO\Installation;
use SolidInvoice\InstallBundle\Step\CreateDatabaseStep;
use SolidInvoice\InstallBundle\Step\InstallationStepInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use function iterator_to_array;

#[CoversClass(CreateDatabaseStep::class)]
final class CreateDatabaseStepTest extends KernelTestCase
{
    public function testPriority(): void
    {
        self::assertSame(20, CreateDatabaseStep::priority());
    }

    public function testGetLabel(): void
    {
        self::assertSame('Creating database', CreateDatabaseStep::getLabel());
    }

    public function testStepImplementsInstallationStepInterface(): void
    {
        self::assertTrue(is_a(CreateDatabaseStep::class, InstallationStepInterface::class, true));
    }

    /**
     * Hosted databases exist before the installation. Creating one again is an error on PostgreSQL and MySQL.
     */
    public function testAnExistingDatabaseIsKept(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $step = new CreateDatabaseStep(
            $container->get('doctrine'),
            (string) $container->getParameter('kernel.project_dir'),
            $container->get('translator'),
        );

        $log = iterator_to_array($step->execute(new Installation(), static fn (string $line): array => [$line]), false);

        self::assertCount(1, $log);
    }
}
