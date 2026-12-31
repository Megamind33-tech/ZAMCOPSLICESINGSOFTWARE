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

namespace SolidInvoice\MailerBundle\Listener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mime\Email;
use function base64_decode;
use function hash;
use function is_string;
use function preg_replace_callback;
use function str_contains;
use function substr;

/**
 * Attaches the pictures that are written into an email's HTML, the logo among them. Gmail and Outlook do not
 * show a picture given as a "data:" address.
 *
 * @see \SolidInvoice\MailerBundle\Tests\Listener\EmbedImagesListenerTest
 */
#[AsEventListener(event: MessageEvent::class, priority: -512)]
final class EmbedImagesListener
{
    public function __invoke(MessageEvent $event): void
    {
        $message = $event->getMessage();

        // After the body is rendered, and only on the way out, so that a picture is attached once
        if ($event->isQueued() || ! $message instanceof Email) {
            return;
        }

        $html = $message->getHtmlBody();

        if (! is_string($html) || ! str_contains($html, 'src="data:image/')) {
            return;
        }

        $names = [];
        $html = preg_replace_callback(
            '#src="data:image/(png|jpe?g|gif);base64,([A-Za-z0-9+/=]+)"#',
            static function (array $match) use ($message, &$names): string {
                [$whole, $type, $data] = $match;

                if (! isset($names[$data])) {
                    $bytes = base64_decode($data, true);

                    if (false === $bytes) {
                        return $whole;
                    }

                    $names[$data] = 'image-' . substr(hash('sha256', $bytes), 0, 16) . '.' . $type;
                    $message->embed($bytes, $names[$data], 'image/' . ('jpg' === $type ? 'jpeg' : $type));
                }

                return 'src="cid:' . $names[$data] . '"';
            },
            $html,
        );

        $message->html($html);
    }
}
