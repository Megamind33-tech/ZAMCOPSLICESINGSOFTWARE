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

namespace SolidInvoice\MailerBundle\Tests\Listener;

use PHPUnit\Framework\TestCase;
use SolidInvoice\MailerBundle\Listener\EmbedImagesListener;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use function base64_encode;

final class EmbedImagesListenerTest extends TestCase
{
    public function testAPictureInTheHtmlIsAttachedOnce(): void
    {
        $image = '<img src="data:image/png;base64,' . base64_encode('picture') . '"/>';
        $email = (new Email())->html($image . $image);

        (new EmbedImagesListener())($this->event($email, false));

        self::assertStringNotContainsString('data:image', (string) $email->getHtmlBody());
        self::assertCount(1, $email->getAttachments());
        self::assertStringContainsString('src="cid:' . $email->getAttachments()[0]->getFilename() . '"', (string) $email->getHtmlBody());
    }

    public function testNothingIsAttachedWhileTheEmailIsQueued(): void
    {
        $email = (new Email())->html('<img src="data:image/png;base64,' . base64_encode('picture') . '"/>');

        (new EmbedImagesListener())($this->event($email, true));

        self::assertCount(0, $email->getAttachments());
    }

    private function event(Email $email, bool $queued): MessageEvent
    {
        $envelope = new Envelope(new Address('from@example.org'), [new Address('to@example.org')]);

        return new MessageEvent($email, $envelope, 'smtp', $queued);
    }
}
