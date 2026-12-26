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

use SolidInvoice\FinanceBundle\Entity\PaymentProof;
use SolidInvoice\FinanceBundle\Service\PaymentProofs;
use SolidInvoice\PaymentBundle\Entity\Payment;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Mime\MimeTypes;
use function sprintf;

/**
 * Shows the uploaded proof of a payment to signed-in staff.
 */
final readonly class ViewPaymentProof
{
    public function __construct(
        private PaymentProofs $proofs,
    ) {
    }

    public function __invoke(Payment $payment): Response
    {
        $proof = $this->proofs->of($payment);

        if (! $proof instanceof PaymentProof) {
            throw new NotFoundHttpException();
        }

        $extension = MimeTypes::getDefault()->getExtensions($proof->getMimeType())[0] ?? 'bin';

        return new Response($proof->getContent(), Response::HTTP_OK, [
            'Content-Type' => $proof->getMimeType(),
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, sprintf('proof-of-payment.%s', $extension)),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
