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

namespace SolidInvoice\FinanceBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SolidInvoice\FinanceBundle\Entity\PaymentProof;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use function hash_file;

/**
 * Keeps the proof of payment that must come with money recorded by hand.
 *
 * @see \SolidInvoice\LicensingBundle\ Tests\Functional\PaymentProofTest
 */
final readonly class PaymentProofs
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    /**
     * What an uploaded proof must satisfy before its payment is recorded.
     *
     * @return list<Constraint>
     */
    public function constraints(): array
    {
        return [
            new Assert\File(maxSize: '5M', mimeTypes: ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], mimeTypesMessage: 'payment.proof.type'),
            new Assert\Callback(function (mixed $file, ExecutionContextInterface $context): void {
                if ($file instanceof UploadedFile && $file->isValid() && $this->isUsed($file)) {
                    $context->addViolation('payment.proof.used');
                }
            }),
        ];
    }

    public function attach(Payment $payment, UploadedFile $file, string $uploadedBy): void
    {
        $this->entityManager->persist(new PaymentProof(
            $payment,
            $file->getContent(),
            (string) $file->getMimeType(),
            (string) hash_file('sha256', $file->getPathname()),
            $uploadedBy,
            $this->clock->now(),
        ));
        $this->entityManager->flush();
    }

    public function of(Payment $payment): ?PaymentProof
    {
        return $this->entityManager->getRepository(PaymentProof::class)->findOneBy(['payment' => $payment]);
    }

    /** Whether the same file already stands behind money that counts. A cancelled payment frees its proof. */
    private function isUsed(UploadedFile $file): bool
    {
        return 0 < (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(proof.id)')
            ->from(PaymentProof::class, 'proof')
            ->join('proof.payment', 'payment')
            ->where('proof.sha256 = :sha256')
            ->andWhere('payment.status IN (:counting)')
            ->setParameter('sha256', (string) hash_file('sha256', $file->getPathname()))
            ->setParameter('counting', [PaymentStatus::Captured->value, PaymentStatus::New->value, PaymentStatus::Pending->value])
            ->getQuery()
            ->getSingleScalarResult();
    }
}
