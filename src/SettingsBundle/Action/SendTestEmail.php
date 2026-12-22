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

namespace SolidInvoice\SettingsBundle\Action;

use Psr\Log\LoggerInterface;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\MailerBundle\Email\TestEmail;
use SolidInvoice\MailerBundle\Service\MailConnection;
use SolidInvoice\UserBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mailer\Exception\ExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Tries out the mail account with an email to the person who asks.
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\ClientMailTest
 */
#[IsGranted(StaffRole::Administrator->value)]
final class SendTestEmail extends AbstractController
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly MailConnection $connection,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $back = $this->redirectToRoute('_settings', ['section' => 'email']);

        if (! $this->isCsrfTokenValid('test_email', $request->request->getString('_token'))) {
            $this->addFlash('error', 'licence.flash.invalid_csrf');

            return $back;
        }

        if (! $this->connection->isConnected()) {
            $this->addFlash('error', 'settings.mail_test.not_connected');

            return $back;
        }

        try {
            $this->mailer->send(new TestEmail((string) $user->getEmail()));
            $this->addFlash('success', $this->translator->trans('settings.mail_test.sent', ['%address%' => (string) $user->getEmail()]));
        } catch (ExceptionInterface $e) {
            $this->logger->error('The test email could not be sent.', ['exception' => $e]);
            $this->addFlash('error', $this->translator->trans('settings.mail_test.failed', ['%reason%' => $e->getMessage()]));
        }

        return $back;
    }
}
