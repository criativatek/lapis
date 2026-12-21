<?php

namespace App\Support\Export;

use Illuminate\Support\Str;

/**
 * How a header of the INOVAR grid is compared with a name of ours.
 *
 * ONE RULE, IN ONE PLACE: accents, case, repeated spaces and punctuation do not
 * count — «Compreensão Oral», «COMPREENSAO ORAL» and «Compreensão-oral» are the
 * same name. Nothing else does: no prefixes, no edit distance, no «looks like».
 * The two sides are written by the same school about the same subject, and a
 * column filled with another domain's marks is the failure this flow exists to
 * avoid — when the names do not agree after this, the teacher says which it is.
 */
final class InovarHeaderName
{
    /** A header that names the level or the classification, once normalised. */
    protected const NAMES_A_LEVEL = '/^(nivel|classificacao)( |$)/';

    /** «Compreensão-oral» → «compreensao oral»; null when nothing comparable is left. */
    public static function normalize(string $value): ?string
    {
        $folded = Str::of($value)->ascii()->lower()->replaceMatches('/[^a-z0-9]+/', ' ')->trim()->value();

        return $folded === '' ? null : $folded;
    }

    /**
     * Whether the header names a LEVEL column — «Nível», «NIVEL», «Classificação
     * final». Narrow on purpose: it has to START with the word, because the cost
     * of a wrong recognition is a mark written in the wrong column.
     */
    public static function namesALevel(string $header): bool
    {
        $normalized = self::normalize($header);

        return $normalized !== null && preg_match(self::NAMES_A_LEVEL, $normalized) === 1;
    }
}
