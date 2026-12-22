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

namespace SolidInvoice\LicensingBundle\Twig;

use DateTimeImmutable;
use Money\Currency;
use Money\Money;
use SolidInvoice\LicensingBundle\Entity\LicenceType;
use SolidInvoice\LicensingBundle\Repository\LicenceTypeRepository;
use SolidInvoice\LicensingBundle\Tariff\QuestionKind;
use SolidInvoice\LicensingBundle\Tariff\Tariff;
use SolidInvoice\MoneyBundle\Formatter\MoneyFormatterInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Attribute\AsTwigFunction;
use function array_filter;
use function array_values;

final readonly class TariffExtension
{
    public function __construct(
        private TranslatorInterface $translator,
        private MoneyFormatterInterface $formatter,
        private LicenceTypeRepository $types,
    ) {
    }

    /**
     * @param array<string, bool|int|string> $answers
     *
     * @return array<string, string> question => answer, both as text
     */
    #[AsTwigFunction('tariff_answers')]
    public function answers(LicenceType $type, array $answers): array
    {
        $list = [];

        foreach ($type->getTariff()?->getQuestions() ?? [] as $question) {
            if (! isset($answers[$question->key]) || ! $question->isAsked($answers)) {
                continue;
            }

            $answer = $answers[$question->key];
            $list[$this->translator->trans('licence.question.' . $question->key)] = match ($question->kind) {
                QuestionKind::Number => (string) $answer,
                QuestionKind::Money => $this->formatter->format(new Money((string) $answer, new Currency($type->getCurrency()))),
                QuestionKind::Choice => $this->translator->trans('licence.choice.' . $answer),
                QuestionKind::YesNo => $this->translator->trans(true === $answer ? 'label.yes' : 'label.no'),
                QuestionKind::Date => new DateTimeImmutable((string) $answer)->format('d M Y'),
            };
        }

        return $list;
    }

    /**
     * The index all tariffs share, as a percentage.
     */
    #[AsTwigFunction('tariff_price_index')]
    public function priceIndex(): ?float
    {
        $type = $this->types->findOneBy(['tariff' => Tariff::cases()]);

        return $type instanceof LicenceType ? $type->getPriceIndex() / 100 : null;
    }

    /**
     * Offered tariffs of which a fee still has to be decided.
     *
     * @return list<LicenceType>
     */
    #[AsTwigFunction('tariffs_without_fee')]
    public function withoutFee(): array
    {
        return array_values(array_filter($this->types->findBy(['active' => true], ['name' => 'ASC']), static fn (LicenceType $type): bool => $type->hasUnsetRate()));
    }
}
