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
     */
    public function __construct(
        public string $key,
        public QuestionKind $kind = QuestionKind::Number,
        public array $choices = [],
        public array $when = [],
        public int $min = 1,
        public int $max = 1_000_000,
    ) {
    }

    /**
     * @param array<array-key, mixed> $answers normalised, or as a form posted them
     */
    public function isAsked(array $answers): bool
    {
        foreach ($this->when as $question => $values) {
            $answer = $answers[$question] ?? null;
            $answer = is_bool($answer) ? ($answer ? '1' : '0') : $answer;

            if (! is_scalar($answer) || ! in_array((string) $answer, $values, true)) {
                return false;
            }
        }

        return true;
    }
}
