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

namespace SolidInvoice\LicensingBundle\Message;

use Symfony\Component\Uid\Ulid;

/**
 * Email an invoice, an estimate, an issued document or a statement to its client. Queued in the same transaction that creates
 * the thing to send, so nothing is sent that was not saved, and a mail server that is down for a
 * moment holds nobody up.
 */
final readonly class SendToClient
{
    public const string INVOICE = 'invoice';

    public const string DOCUMENT = 'document';

    /** Its id is that of the client. */
    public const string STATEMENT = 'statement';

    /** Its id is that of the application. */
    public const string ESTIMATE = 'estimate';

    /**
     * @param self::* $kind
     */
    public function __construct(
        public string $kind,
        public Ulid $id,
        public Ulid $companyId,
        public ?string $from = null,
        public ?string $until = null,
    ) {
    }
}
