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

namespace SolidInvoice\LicensingBundle\Service;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SolidInvoice\FinanceBundle\Entity\Receipt;
use SolidInvoice\FinanceBundle\Service\AllocationLedger;
use SolidInvoice\LicensingBundle\Entity\IssuedDocument;
use SolidInvoice\LicensingBundle\Entity\Licence;
use SolidInvoice\LicensingBundle\Enum\LicenceStatus;
use SolidInvoice\LicensingBundle\Enum\VerificationStatus;
use SolidInvoice\LicensingBundle\Model\DocumentVerification;
use SolidWorx\Platform\PlatformBundle\Tenant\TenantManager;
use function preg_replace;
use function strlen;
use function strtolower;

/**
 * Answers "is this document genuine, and does it still stand?" for anyone holding its code.
 */
final readonly class DocumentVerifier
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TenantManager $tenantManager,
        private AllocationLedger $ledger,
        private ClockInterface $clock,
    ) {
    }

    public function verify(string $code): ?DocumentVerification
    {
        // Typed from paper, so spaces, dashes and capitals are forgiven.
        $code = strtolower((string) preg_replace('/[\s-]+/', '', $code));

        if (strlen($code) !== 32) {
            return null;
        }

        // The person checking may be signed in to another company, or to none.
        return $this->tenantManager->runWithoutFilter(function () use ($code): ?DocumentVerification {
            $document = $this->entityManager->getRepository(IssuedDocument::class)->findOneBy(['verificationCode' => $code]);

            if (! $document instanceof IssuedDocument) {
                return null;
            }

            $status = match (true) {
                $document->getLicence() instanceof Licence => $this->licenceStatus($document->getLicence()),
                $document->getReceipt() instanceof Receipt => $this->receiptStatus($document->getReceipt()),
                default => null,
            };

            return $status instanceof VerificationStatus
                ? new DocumentVerification($document->getKind(), $document->getNumber(), $document->getFacts(), $status)
                : null;
        });
    }

    private function licenceStatus(Licence $licence): VerificationStatus
    {
        $today = DateTimeImmutable::createFromInterface($this->clock->now())->format('Y-m-d');

        // The dates decide before the stored status: expiry is only recorded when the daily job runs.
        return match (true) {
            LicenceStatus::Revoked === $licence->getStatus() => VerificationStatus::Revoked,
            $licence->getValidUntil()->format('Y-m-d') < $today, LicenceStatus::Expired === $licence->getStatus() => VerificationStatus::Expired,
            LicenceStatus::Suspended === $licence->getStatus() => VerificationStatus::Suspended,
            $licence->getValidFrom()->format('Y-m-d') > $today => VerificationStatus::NotYetValid,
            default => VerificationStatus::Valid,
        };
    }

    private function receiptStatus(Receipt $receipt): VerificationStatus
    {
        return $this->ledger->held($receipt->getPayment())->isLessThan($receipt->getAmount()) ? VerificationStatus::Reversed : VerificationStatus::Valid;
    }
}
