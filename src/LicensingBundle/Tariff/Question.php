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

namespace SolidInvoice\LicensingBundle\Tariff;

use function in_array;
use function is_bool;
use function is_scalar;

/**
 * One thing a tariff needs to know before the fee can be worked out.
 */
final readonly class Question
{
    /**
     * @param list<string>                $choices
     * @param array<string, list<string>> $when    asked only if each of these questions has one of these answers
     * @param array<string, list<string>> $orWhen  or if each of these has
     * @param bool|null                   $default what no answer means; null when it has to be answered
     */
    public function __construct(
        public string $key,
        public QuestionKind $kind = QuestionKind::Number,
        public array $choices = [],
        public array $when = [],
        public int $min = 1,
        public int $max = 1_000_000,
        public array $orWhen = [],
        public ?bool $default = null,
    ) {
    }

    /**
     * @param array<array-key, mixed> $answers normalised, or as a form posted them
     */
    public function isAsked(array $answers): bool
    {
        return $this->matches($this->when, $answers) || ([] !== $this->orWhen && $this->matches($this->orWhen, $answers));
    }

    /**
     * @param array<string, list<string>> $conditions
     * @param array<array-key, mixed>     $answers
     */
    private function matches(array $conditions, array $answers): bool
    {
        foreach ($conditions as $question => $values) {
            $answer = $answers[$question] ?? null;
            $answer = is_bool($answer) ? ($answer ? '1' : '0') : $answer;

            if (! is_scalar($answer) || ! in_array((string) $answer, $values, true)) {
                return false;
            }
        }

        return true;
    }
}
