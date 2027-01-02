<?php

namespace App\Support\Assessment;

use RuntimeException;

/**
 * Thrown when a submitted score falls outside the item's own range.
 *
 * - Above: a question's own points_possible is a hard ceiling regardless of
 *   is_bonus — bonus only excuses an item from the denominator (§4.2), it
 *   never raises what a single question can itself be worth.
 * - Below zero: only a deduction (a bonus item with cotação 0) takes a
 *   negative mark. On any other question a negative has no reading.
 *
 * One exception for both, so every caller that already refuses a score above
 * the ceiling (the grid, the restore with replacement) refuses a negative one
 * the same way.
 */
class ScoreExceedsMaximumException extends RuntimeException
{
    public static function make(string $itemCode, string $pointsEarned, string $pointsPossible): self
    {
        return new self(__(
            'A nota :earned na questão :code excede a cotação máxima (:max).',
            ['earned' => $pointsEarned, 'code' => $itemCode, 'max' => $pointsPossible],
        ));
    }

    public static function belowZero(string $itemCode, string $pointsEarned): self
    {
        return new self(__(
            'A nota :earned na questão :code é inferior a 0. Só um item de desconto aceita valores negativos.',
            ['earned' => $pointsEarned, 'code' => $itemCode],
        ));
    }
}
