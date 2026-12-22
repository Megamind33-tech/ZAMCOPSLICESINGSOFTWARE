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

namespace SolidInvoice\MailerBundle\Service;

use SolidInvoice\MailerBundle\Factory\MailerConfigFactory;
use SolidInvoice\SettingsBundle\SystemConfig;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Attribute\AsTwigFunction;
use function str_starts_with;

/**
 * Whether there is a mail account to send with. Without one, sending succeeds and goes nowhere.
 */
final readonly class MailConnection
{
    public function __construct(
        private SystemConfig $config,
        #[Autowire(env: 'SOLIDINVOICE_MAILER_DSN')]
        private string $dsn,
    ) {
    }

    #[AsTwigFunction('mail_connected')]
    public function isConnected(): bool
    {
        return '' !== (string) $this->config->get(MailerConfigFactory::CONFIG_KEY) || ('' !== $this->dsn && ! str_starts_with($this->dsn, 'null:'));
    }
}
