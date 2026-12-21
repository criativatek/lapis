<?php

namespace App\Support\Export;

/**
 * What the teacher said about the grid's columns that did not name a domain
 * unambiguously: «this column is that domain» or «leave this column alone».
 *
 * It travels the way the student resolutions do — preview, then confirm — and,
 * like them, it is an ANSWER and never an instruction: the builder re-checks
 * every entry against the class profile and the file on disk.
 */
final class InovarColumnMapping
{
    /** The teacher's «Não preencher esta coluna». */
    public const IGNORE = 'ignore';

    /**
     * Whatever the browser sent, reduced to column letter → domain id or IGNORE.
     * Anything that is not that shape is dropped, never coerced.
     *
     * @param  array<array-key, mixed>|null  $given
     * @return array<string, int|string>
     */
    public static function sanitize(?array $given): array
    {
        $mapping = [];

        foreach ($given ?? [] as $column => $choice) {
            $letter = strtoupper(trim((string) $column));

            if (preg_match('/^[A-Z]{1,3}$/', $letter) !== 1) {
                continue;
            }

            if ($choice === self::IGNORE) {
                $mapping[$letter] = self::IGNORE;
            } elseif ((is_int($choice) || (is_string($choice) && ctype_digit($choice))) && (int) $choice > 0) {
                $mapping[$letter] = (int) $choice;
            }
        }

        return $mapping;
    }
}
