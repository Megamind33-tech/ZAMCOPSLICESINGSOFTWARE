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

namespace SolidInvoice\McpBundle\Mcp;

use Mcp\Exception\ToolCallException;
use SolidInvoice\CoreBundle\Feature\OfficeFeatures;
use SolidInvoice\CoreBundle\Security\BillingVoter;
use SolidInvoice\CoreBundle\Security\IncomeVoter;
use SolidInvoice\McpBundle\Security\McpScope;
use SolidInvoice\SaasBundle\Feature\Feature;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Enforces that the current MCP request carries the required OAuth scope.
 * Tools call {@see require()} at the top of every handler method.
 */
final readonly class McpScopeGuard
{
    public function __construct(
        private McpSecurityContext $context,
        private AuthorizationCheckerInterface $authorization,
        private OfficeFeatures $officeFeatures,
    ) {
    }

    /**
     * @throws ToolCallException unless this person may change invoices and payments
     */
    public function requireBilling(): void
    {
        $this->require(McpScope::Write);

        if (! $this->authorization->isGranted(BillingVoter::MANAGE)) {
            throw new ToolCallException('Only staff with the Finance role can change invoices and payments.');
        }
    }

    /**
     * @throws ToolCallException unless this person may see what the office earns
     */
    public function requireIncome(): void
    {
        $this->require(McpScope::Read);

        if (! $this->authorization->isGranted(IncomeVoter::VIEW)) {
            throw new ToolCallException('Your role does not include the income figures.');
        }
    }

    /**
     * @throws ToolCallException if the office does not use this feature
     */
    public function requireFeature(Feature $feature): void
    {
        if (! $this->officeFeatures->uses($feature)) {
            throw new ToolCallException('This office does not use this feature.');
        }
    }

    /**
     * @throws ToolCallException if the current token lacks the required scope
     */
    public function require(McpScope $required): void
    {
        $granted = $this->context->getScopes();

        if (! McpScope::satisfies($granted, $required)) {
            throw new ToolCallException(sprintf(
                'This tool requires the "%s" scope. Granted: %s.',
                $required->value,
                $granted === [] ? '(none)' : implode(', ', $granted),
            ));
        }
    }
}
