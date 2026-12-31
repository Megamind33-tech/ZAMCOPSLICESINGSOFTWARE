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

use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\ClientBundle\Entity\Address;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Entity\Contact;
use SolidInvoice\ClientBundle\Enum\ChainBilling;
use SolidInvoice\ClientBundle\Repository\ClientRepository;
use SolidInvoice\CoreBundle\Doctrine\Filter\OwnClientsFilter;
use SolidInvoice\CoreBundle\Entity\CustomField\CustomField;
use SolidInvoice\CoreBundle\Entity\CustomField\CustomFieldValue;
use SolidInvoice\CoreBundle\Enum\CustomFieldTarget;
use SolidInvoice\CoreBundle\Repository\CustomFieldRepository;
use SolidInvoice\FinanceBundle\Service\Actor;
use SolidInvoice\FinanceBundle\Service\AuditTrail;
use SolidInvoice\FinanceBundle\Service\FinanceTransaction;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\LicensingBundle\Entity\Assessment;
use SolidInvoice\LicensingBundle\Entity\IssuedDocument;
use SolidInvoice\LicensingBundle\Entity\Licence;
use SolidInvoice\LicensingBundle\Entity\LicenceApplication;
use SolidInvoice\LicensingBundle\Enum\ApplicationStatus;
use SolidInvoice\LicensingBundle\Enum\LicenceStatus;
use SolidInvoice\LicensingBundle\Exception\LicensingException;
use SolidInvoice\LicensingBundle\Model\Estimate;
use SolidInvoice\LicensingBundle\Model\Statement;
use Symfony\Component\Uid\Ulid;
use Twig\Attribute\AsTwigFunction;
use function array_filter;
use function array_map;
use function array_values;
use function sprintf;
use function trim;

/**
 * Chains of shops. Every shop is a client of its own, with its own manager, measurements and licence. The chain is
 * the client who is the head office. It says whether the head office pays for all shops, or every shop for itself.
 *
 * @phpstan-type ShopRow array{client: Client, applications: list<array{application: LicenceApplication, fee: ?Assessment, invoice: ?Invoice, ready: bool}>, licences: list<Licence>}
 *
 * @see \SolidInvoice\LicensingBundle\Tests\Functional\ChainTest
 */
final readonly class Chains
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClientRepository $clients,
        private CustomFieldRepository $fields,
        private ClientOfficers $officers,
        private FinanceTransaction $transaction,
        private AuditTrail $audit,
    ) {
    }

    /**
     * The chain a shop belongs to. Another officer may look after it, so it is not necessarily open to who asks.
     */
    #[AsTwigFunction('chain_of')]
    public function of(Client $shop): ?Client
    {
        return $this->load($shop->getChain());
    }

    /**
     * The head office that pays for this shop, or null when the client pays for itself.
     */
    #[AsTwigFunction('chain_payer')]
    public function payer(Client $shop): ?Client
    {
        $chain = $this->of($shop);

        return ChainBilling::Together === $chain?->getChainBilling() ? $chain : null;
    }

    /**
     * Who gets an invoice, document or statement: the client, and the head office with the licences it paid for.
     *
     * @return list<Client>
     */
    public function readers(Estimate | Invoice | IssuedDocument | Statement $subject): array
    {
        $readers = [];
        $payer = $subject instanceof IssuedDocument ? $subject->getLicence()?->getApplication()->getInvoice() : null;

        foreach ([$subject->getClient(), $payer instanceof Invoice ? $this->clientOf($payer) : null] as $client) {
            $client = $this->load($client);

            if ($client instanceof Client) {
                $readers[(string) $client->getId()] = $client;
            }
        }

        return array_values($readers);
    }

    /**
     * @return list<Client>
     */
    public function shops(Client $chain): array
    {
        return $this->clients->findBy(['chain' => $chain], ['name' => 'ASC']);
    }

    /**
     * The shops, and the head office itself when it has something licensed too, with where each of them stands.
     *
     * @return list<ShopRow>
     */
    public function overview(Client $chain): array
    {
        $rows = $fees = $invoices = [];
        $members = [$chain, ...$this->shops($chain)];

        foreach ($members as $client) {
            $rows[(string) $client->getId()] = ['client' => $client, 'applications' => [], 'licences' => []];
        }

        $applications = $this->entityManager->getRepository(LicenceApplication::class)->findBy(['client' => $members, 'status' => [ApplicationStatus::Draft, ApplicationStatus::Submitted, ApplicationStatus::Assessed, ApplicationStatus::Approved]], ['number' => 'ASC']);

        foreach ($this->entityManager->getRepository(Assessment::class)->findBy(['application' => $applications]) as $assessment) {
            $fees[(string) $assessment->getApplication()->getId()] = $assessment;
        }

        // Read on purpose: the invoice of a chain that a shop belonged to before may be out of sight.
        foreach ($this->entityManager->getRepository(Invoice::class)->findBy(['id' => array_values(array_filter(array_map(static fn (LicenceApplication $application): ?Ulid => $application->getInvoice()?->getId(), $applications)))]) as $invoice) {
            $invoices[(string) $invoice->getId()] = $invoice;
        }

        foreach ($applications as $application) {
            $rows[(string) $application->getClient()->getId()]['applications'][] = [
                'application' => $application,
                'fee' => $fees[(string) $application->getId()] ?? null,
                'invoice' => $invoices[(string) $application->getInvoice()?->getId()] ?? null,
                'ready' => ApplicationStatus::Approved === $application->getStatus() && ! $application->getInvoice() instanceof Invoice,
            ];
        }

        foreach ($this->entityManager->getRepository(Licence::class)->findBy(['client' => $members, 'status' => [LicenceStatus::Active, LicenceStatus::Expired]], ['number' => 'ASC']) as $licence) {
            $rows[(string) $licence->getClient()->getId()]['licences'][] = $licence;
        }

        if ([] === $rows[(string) $chain->getId()]['applications'] && [] === $rows[(string) $chain->getId()]['licences']) {
            unset($rows[(string) $chain->getId()]);
        }

        return array_values($rows);
    }

    /**
     * Makes a client a chain, or changes how a chain pays. Invoices that exist already stay as they are.
     */
    public function setBilling(Client $chain, ChainBilling $billing, Actor $by): void
    {
        $this->transaction->run(function () use ($chain, $billing, $by): void {
            if ($chain->getChain() instanceof Client) {
                throw LicensingException::because(sprintf('%s is itself a shop of a chain.', $chain->getName()));
            }

            if ($chain->getChainBilling() === $billing) {
                return;
            }

            $chain->setChainBilling($billing);
            $this->entityManager->flush();
            $this->audit->record('chain.billing_set', 'Client', (string) $chain->getId()?->toBase58(), $by, ['client' => (string) $chain->getName(), 'billing' => $billing->value]);

            foreach ($this->shops($chain) as $shop) {
                $this->follow($shop, $chain, $by);
            }
        });
    }

    /**
     * Registers a new shop with its manager, who gets the licence of the shop.
     *
     * @param array{name: string, first_name: string, last_name?: ?string, email: string, mobile?: ?string, street?: ?string, city?: ?string} $details
     */
    public function open(Client $chain, array $details, Actor $by): Client
    {
        return $this->transaction->run(function () use ($chain, $details, $by): Client {
            $name = trim($details['name']);

            if ($this->clients->findOneByNameIncludingArchived($name) instanceof Client) {
                throw LicensingException::because(sprintf('There is already a client called %s. Add that one, or give this shop a name of its own.', $name));
            }

            $shop = new Client()->setName($name)->setCurrencyCode($chain->getCurrencyCode())->setOfficerId($chain->getOfficerId());
            $shop->setCompany($chain->getCompany());
            $manager = new Contact()->setFirstName($details['first_name'])->setLastName($details['last_name'] ?? null)->setEmail($details['email']);
            $manager->setCompany($chain->getCompany());
            $shop->addContact($manager);

            if ('' !== trim(($details['street'] ?? '') . ($details['city'] ?? ''))) {
                $address = new Address()->setStreet1($details['street'] ?? null)->setCity($details['city'] ?? null)->setCountry('ZM');
                $address->setCompany($chain->getCompany());
                $shop->addAddress($address);
            }

            $this->entityManager->persist($shop);
            $this->entityManager->flush();
            $this->saveMobile($manager, trim($details['mobile'] ?? ''));
            $this->join($chain, $shop, $by);

            return $shop;
        });
    }

    public function join(Client $chain, Client $shop, Actor $by): void
    {
        $this->transaction->run(function () use ($chain, $shop, $by): void {
            $current = $this->of($shop);

            $refusal = match (true) {
                ! $chain->getChainBilling() instanceof ChainBilling => sprintf('Say first how %s pays for its shops.', $chain->getName()),
                $shop === $chain => 'A chain cannot be a shop of itself.',
                $shop->getChainBilling() instanceof ChainBilling => sprintf('%s is a chain itself.', $shop->getName()),
                $current instanceof Client => sprintf('%s already belongs to %s.', $shop->getName(), $current->getName()),
                $shop->getCurrency()->getCode() !== $chain->getCurrency()->getCode() => 'The shop is billed in another currency than the chain.',
                default => null,
            };

            if (null !== $refusal) {
                throw LicensingException::because($refusal);
            }

            $shop->setChain($chain);
            $this->entityManager->flush();
            $this->audit->record('chain.shop_added', 'Client', (string) $shop->getId()?->toBase58(), $by, ['client' => (string) $shop->getName(), 'chain' => (string) $chain->getName()]);
            $this->follow($shop, $chain, $by);
        });
    }

    /**
     * For a shop that was sold or registered by mistake. It keeps its licences.
     */
    public function leave(Client $chain, Client $shop, Actor $by): void
    {
        $this->transaction->run(function () use ($chain, $shop, $by): void {
            if ($shop->getChain() !== $chain) {
                throw LicensingException::because(sprintf('%s is not a shop of %s.', $shop->getName(), $chain->getName()));
            }

            $shop->setChain(null);
            $this->entityManager->flush();
            $this->audit->record('chain.shop_removed', 'Client', (string) $shop->getId()?->toBase58(), $by, ['client' => (string) $shop->getName(), 'chain' => (string) $chain->getName()]);
        });
    }

    /** One invoice for all shops can only be collected by one officer. */
    private function follow(Client $shop, Client $chain, Actor $by): void
    {
        if (ChainBilling::Together === $chain->getChainBilling()) {
            $this->officers->follow($shop, $chain, $by);
        }
    }

    private function saveMobile(Contact $manager, string $mobile): void
    {
        $field = '' === $mobile ? null : $this->fields->findOneByTargetAndKey(CustomFieldTarget::CONTACT, 'mobile');

        if ($field instanceof CustomField && null !== $manager->getId()) {
            $value = new CustomFieldValue()->setField($field)->setTarget(CustomFieldTarget::CONTACT)->setTargetId($manager->getId())->setValue($mobile);
            $value->setCompany($manager->getCompany());
            $this->entityManager->persist($value);
            $this->entityManager->flush();
        }
    }

    private function clientOf(Invoice $invoice): ?Client
    {
        return OwnClientsFilter::without($this->entityManager, fn (): ?Client => $invoice->getClient());
    }

    private function load(?Client $client): ?Client
    {
        OwnClientsFilter::without($this->entityManager, fn () => $this->clients->initializeArchived($client));

        return $client;
    }
}
