<?php

namespace App\Support\Assessment;

/**
 * How a NORMALIZED percentage is written for a human: CUT, never rounded.
 *
 * The engine assigns the band (menção/nível) from the unrounded value
 * (`CalculationEngine`, inclusive bounds, six decimals). Rounding half up for
 * display made 49.46 read «49,5» beside «Insuficiente» — 49.5 being the very
 * threshold of «Suficiente». Cutting toward zero (values are ≥ 0) keeps the
 * promise: a shown figure never looks like it reached a threshold the real
 * value did not. The seeded bounds are one-decimal thresholds (x.5 / x.499999),
 * so a one-decimal cut can never land on the other side of one.
 *
 * DISPLAY ONLY. Stored values, the proposal's rounding and every decision keep
 * the exact value. Not for weights, shares of students or other percentages
 * that are not a result. The TypeScript twin is `truncatePercent` in
 * resources/js/lib/results.ts.
 */
final class PercentageDisplay
{
    /**
     * «49.46» → «49.4», with a dot. Null for an absent or non-numeric value.
     */
    public static function truncate(mixed $value, int $decimals = 1): ?string
    {
        if ($value === null || ! is_numeric($value)) {
            return null;
        }

        // The engine holds six decimals; formatting at six only absorbs binary
        // noise in a float (69.5 → 69.499999…), it never moves a stored value.
        [$integer, $fraction] = explode('.', number_format((float) $value, 6, '.', ''));

        $text = $decimals > 0 ? $integer.'.'.substr($fraction, 0, $decimals) : $integer;

        return preg_replace('/^-(0(\.0*)?)$/', '$1', $text);
    }

    /** The same cut as a number, for a spreadsheet cell that must stay numeric. */
    public static function number(mixed $value, int $decimals = 1): ?float
    {
        $text = self::truncate($value, $decimals);

        return $text === null ? null : (float) $text;
    }
}
