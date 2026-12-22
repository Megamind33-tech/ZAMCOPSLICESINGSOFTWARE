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

namespace SolidInvoice\FinanceBundle\Action;

use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\FinanceBundle\Lenco\LencoException;
use SolidInvoice\FinanceBundle\Lenco\MobileMoney;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use function is_array;
use function is_string;
use function json_decode;

/**
 * Lenco calls this when something happens to a payment. The notification only says which payment to
 * ask Lenco about. Any answer other than 200 makes Lenco send it again later.
 */
final readonly class LencoWebhook
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TenantManager $tenantManager,
        private MobileMoney $mobileMoney,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $body = $request->getContent();
        $signature = (string) $request->headers->get('X-Lenco-Signature');

        // The key of the Lenco account can only be read from within the office that it belongs to.
        foreach ($this->entityManager->getRepository(Company::class)->findAll() as $company) {
            $status = $this->tenantManager->runAs($company, fn (): ?int => $this->mobileMoney->isSignedByLenco($body, $signature) ? $this->handle($body) : null);

            if (null !== $status) {
                return new Response('', $status);
            }
        }

        return new Response('', Response::HTTP_UNAUTHORIZED);
    }

    private function handle(string $body): int
    {
        $event = json_decode($body, true);
        $data = is_array($event) ? $event['data'] ?? null : null;
        $reference = is_array($data) ? $data['reference'] ?? null : null;
        $payment = is_string($reference) ? $this->mobileMoney->find($reference) : null;

        // Transfers, and payments of other systems on the same Lenco account, are none of our business.
        if ($payment instanceof Payment) {
            try {
                $this->mobileMoney->refresh($payment);
            } catch (LencoException) {
                return Response::HTTP_SERVICE_UNAVAILABLE;
            }
        }

        return Response::HTTP_OK;
    }
}
