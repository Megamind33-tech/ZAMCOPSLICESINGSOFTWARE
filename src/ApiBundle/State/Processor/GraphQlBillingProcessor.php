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

namespace SolidInvoice\ApiBundle\State\Processor;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\GraphQl\Mutation;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Override;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\CoreBundle\Feature\OfficeFeatures;
use SolidInvoice\CoreBundle\Security\BillingAccessListener;
use SolidInvoice\CoreBundle\Security\BillingVoter;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use function in_array;

/**
 * Closes the GraphQL mutations of invoices, as {@see BillingAccessListener} does for the REST endpoints.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\BillingAccessTest
 *
 * @implements ProcessorInterface<mixed, mixed>
 */
#[AsDecorator('api_platform.graphql.state_processor', priority: -100)]
final readonly class GraphQlBillingProcessor implements ProcessorInterface
{
    /**
     * @param ProcessorInterface<mixed, mixed> $inner
     */
    public function __construct(
        #[AutowireDecorated]
        private ProcessorInterface $inner,
        private Security $security,
        private OfficeFeatures $officeFeatures,
    ) {
    }

    #[Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if ($operation instanceof Mutation && ! $this->officeFeatures->usesResource($operation->getClass())) {
            throw new AccessDeniedException('This office does not use this feature.');
        }

        if ($operation instanceof Mutation
            && (in_array($operation->getClass(), BillingAccessListener::RESOURCES, true) || (Client::class === $operation->getClass() && $operation instanceof DeleteOperationInterface))
            && ! $this->security->isGranted(BillingVoter::MANAGE)
        ) {
            throw new AccessDeniedException('Only staff with the Finance role can change invoices and payments.');
        }

        return $this->inner->process($data, $operation, $uriVariables, $context);
    }
}
