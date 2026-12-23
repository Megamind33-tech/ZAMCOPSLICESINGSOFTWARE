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

use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\ClientBundle\Repository\ClientRepository;
use SolidInvoice\CoreBundle\Enum\StaffRole;
use SolidInvoice\LicensingBundle\Entity\IssuedDocument;
use SolidInvoice\LicensingBundle\Entity\Licence;
use SolidInvoice\LicensingBundle\Enum\LicenceStatus;
use SolidInvoice\LicensingBundle\Repository\LicenceApplicationRepository;
use Symfony\Bridge\Twig\Attribute\Template;
use Symfony\Bundle\SecurityBundle\Security;

final readonly class ViewLicence
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClientRepository $clients,
        private Security $security,
        private LicenceApplicationRepository $applications,
    ) {
    }

    /**
     * @return array{licence: Licence, document: ?IssuedDocument, unpaid: bool, renewable: bool, revocable: bool}
     */
    #[Template('@SolidInvoiceLicensing/licence_view.html.twig')]
    public function __invoke(Licence $licence): array
    {
        $this->clients->initializeArchived($licence->getClient());

        return [
            'licence' => $licence,
            'document' => $this->entityManager->getRepository(IssuedDocument::class)->findOneBy(['licence' => $licence]),
            'unpaid' => LicenceStatus::Active === $licence->getStatus() && $licence->getLicenceType()->isPaymentRequiredBeforeIssue() && true === $this->applications->findVisibleInvoice($licence->getApplication())?->getBalance()->isPositive(),
            'renewable' => \in_array($licence->getStatus(), [LicenceStatus::Active, LicenceStatus::Expired], true) && $licence->getLicenceType()->isActive(),
            'revocable' => LicenceStatus::Revoked !== $licence->getStatus() && $this->security->isGranted(StaffRole::Approver->value),
        ];
    }
}
