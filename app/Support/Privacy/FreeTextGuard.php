<?php

namespace App\Support\Privacy;

use Illuminate\Support\Str;

/**
 * THE ONE PLACE WHERE TEXT A TEACHER WROTE BY HAND IS CHECKED BEFORE IT LEAVES.
 *
 * Every other piece of content that reaches the gateway is built field by field
 * by this application (`AiContext`), so what it contains is known. Free text is
 * the opposite: the help question, the objective typed into the strategy
 * suggester, a report section, a disciplinary description. The teacher can write
 * anything in them, and the pattern-based `AiPayloadSanitizer` only sees the
 * shapes it has rules for. This class closes the rest of the gap as far as a
 * word list honestly can, in the same three steps for all four places:
 *
 *   1. KNOWN NAMES      the roster's `Pseudonyms`, when the flow has one. A FULL
 *                       name becomes «Aluno A»; a bare part of a name («a Ana»)
 *                       is never attributed to anybody — it becomes
 *                       «[nome removido]» where nothing comes back, and travels
 *                       as a protected marker where the text does (see
 *                       `Pseudonyms`).
 *   2. UNKNOWN NAMES    a first name from the versioned list of common
 *                       Portuguese given names that is NOT one of the roster's.
 *                       Where nothing comes back (help, strategies) it is
 *                       replaced by «[nome removido]». Where the text returns to
 *                       the teacher (reports, occurrences) the caller carries it
 *                       as a protected marker and puts it back, and `names()`
 *                       plus `capitalisedMidSentence()` say which words.
 *   3. SPECIAL CATEGORIES  a curated list of health, family-context, religion,
 *                       ethnicity and orientation terms. If one is found the
 *                       request is REFUSED — it fails closed, because a
 *                       diagnosis that slipped through is worse than a harmless
 *                       sentence that was stopped.
 *
 * AFTER THIS, THE TEXT STILL GOES THROUGH `AiContext` / `AiPayloadSanitizer`.
 * Nothing here replaces a barrier; it is one earlier in the line.
 *
 * ONLY FOR FREE TEXT. It must never be pointed at the application's own
 * structured context: «Apoio psicopedagógico» is a catalogue designation and
 * contains no more than the fact that a measure exists. The word list would
 * refuse some of those, which is correct for what a teacher typed and wrong for
 * what the application wrote.
 *
 * WHAT IT CANNOT SEE, AND SAYS SO. A name that is not on the list and is not
 * capitalised mid-sentence (a surname alone, a nickname, a name typed in lower
 * case). A condition described without any listed word. A sentence whose
 * meaning is sensitive and whose words are not. The screens say so too.
 */
final class FreeTextGuard
{
    /** What a name that is not coming back is replaced with. */
    public const REMOVED_NAME = '[nome removido]';

    /** The word every pseudonym starts with; never mistaken for a name it hides. */
    private const PSEUDONYM_WORDS = ['Aluno', 'Alunos'];

    /** Abbreviated forms of address, whose full stop does not end a sentence. */
    private const TITLE_ABBREVIATIONS = 'Sr|Sra|Srs|Sras|Dr|Dra|Drs|Dras|Prof|Profa|Profs|Profas|Eng|Enga|Dir|Exmo|Exma|Pe|St|Sta';

    /** @var list<string>|null */
    private static ?array $givenNames = null;

    /** @var list<list<string>>|null folded words of each sensitive entry */
    private static ?array $sensitiveEntries = null;

    /**
     * Steps 1 to 3 for a flow whose text never comes back: pseudonymise, take
     * out unknown names, refuse special categories.
     *
     * @throws SensitiveFreeTextRefused
     */
    public function forOneWayRequest(string $text, Pseudonyms $pseudonyms): string
    {
        // A full name is a pseudonym; a bare part of a name is removed. Nothing
        // here comes back, so a part is never turned into somebody's name.
        $text = $pseudonyms->applyFullNames($text);
        $text = $pseudonyms->replaceParts($text, self::REMOVED_NAME);

        $text = $this->replaceGivenNames($text);

        $this->assertNothingSensitive($text);

        return $text;
    }

    /**
     * Step 3 for text that has already been pseudonymised, and the list of
     * words a rewrite flow must carry as markers (step 2).
     *
     * @param  list<string>  $knownWords  bare parts of the roster's names found in the text (`Pseudonyms::partsIn()`),
     *                                    carried as markers like any other name so they come back exactly as written
     * @return list<string> distinct words to protect, longest first
     *
     * @throws SensitiveFreeTextRefused
     */
    public function forRewrite(string $pseudonymisedText, array $knownWords = []): array
    {
        $this->assertNothingSensitive($pseudonymisedText);

        $words = array_merge($knownWords, $this->givenNamesIn($pseudonymisedText), $this->capitalisedMidSentence($pseudonymisedText));
        $words = array_values(array_unique($words));

        usort($words, fn (string $left, string $right): int => mb_strlen($right) <=> mb_strlen($left));

        return $words;
    }

    /**
     * @throws SensitiveFreeTextRefused naming the term, for the teacher's screen only
     */
    public function assertNothingSensitive(string $text): void
    {
        $term = $this->firstSensitiveTerm($text);

        if ($term !== null) {
            throw new SensitiveFreeTextRefused($term);
        }
    }

    /**
     * The first listed term in the text, as the teacher wrote it, or null.
     */
    public function firstSensitiveTerm(string $text): ?string
    {
        preg_match_all('/[\p{L}\p{N}]+/u', $text, $matches);

        $original = $matches[0];
        $folded = array_map(fn (string $word): string => self::fold($word), $original);

        foreach ($folded as $index => $word) {
            foreach (self::sensitiveEntries() as $entry) {
                $length = $this->matchLength($entry, $folded, $index);

                if ($length > 0) {
                    return implode(' ', array_slice($original, $index, $length));
                }
            }
        }

        return null;
    }

    /**
     * Common given names found in the text, capitalised and whole-word.
     *
     * @return list<string>
     */
    public function givenNamesIn(string $text): array
    {
        $found = [];

        foreach (self::givenNames() as $name) {
            if (preg_match(self::wholeWord($name), $text) === 1) {
                $found[] = $name;
            }
        }

        return $found;
    }

    /**
     * Words that start with a capital letter and are NOT the first word of a
     * sentence: a probable name of a person, a colleague, a place. A false
     * positive is harmless where the text comes back (the word returns), which
     * is the only place this is used.
     *
     * @return list<string>
     */
    public function capitalisedMidSentence(string $text): array
    {
        $found = [];

        preg_match_all('/(?<![\p{L}\p{N}])\p{Lu}\p{Ll}+(?:[\'’-]\p{L}+)*/u', $text, $matches, PREG_OFFSET_CAPTURE);

        foreach ($matches[0] as [$word, $offset]) {
            if (in_array($word, self::PSEUDONYM_WORDS, true)) {
                continue;
            }

            if (! $this->startsSentence($text, (int) $offset)) {
                $found[] = $word;
            }
        }

        return array_values(array_unique($found));
    }

    /** Whether the word at this byte offset opens a sentence, a line or a quotation. */
    private function startsSentence(string $text, int $byteOffset): bool
    {
        $before = substr($text, 0, $byteOffset);

        // Opening quotes, brackets, dashes and bullets do not change whether a
        // sentence is starting.
        $trimmed = (string) preg_replace('/[\s«"“(\[—–*•\-]+$/u', '', $before);
        $gap = substr($before, strlen($trimmed));

        if ($trimmed === '' || str_contains($gap, "\n")) {
            return true;
        }

        // «Sr. Teixeira», «Dra. Costa»: the full stop belongs to a title, and
        // the name after it is in the middle of the sentence.
        if (preg_match('/(?<![\p{L}])(?:'.self::TITLE_ABBREVIATIONS.')\.$/u', $trimmed) === 1) {
            return false;
        }

        return in_array(mb_substr($trimmed, -1), ['.', '!', '?', ':', ';', '…'], strict: true);
    }

    private function replaceGivenNames(string $text): string
    {
        foreach (self::givenNames() as $name) {
            $text = (string) preg_replace(self::wholeWord($name), self::REMOVED_NAME, $text);
        }

        return $text;
    }

    /**
     * @param  list<string>  $entry  folded words, the ones ending in `*` are stems
     * @param  list<string>  $folded  the text's folded words
     * @return int how many words of the text the entry covers, or 0
     */
    private function matchLength(array $entry, array $folded, int $start): int
    {
        foreach ($entry as $offset => $word) {
            $candidate = $folded[$start + $offset] ?? null;

            if ($candidate === null) {
                return 0;
            }

            $matches = str_ends_with($word, '*')
                ? str_starts_with($candidate, substr($word, 0, -1))
                : $candidate === $word;

            if (! $matches) {
                return 0;
            }
        }

        return count($entry);
    }

    private static function wholeWord(string $name): string
    {
        return '/(?<![\p{L}\p{N}])'.preg_quote($name, '/').'(?![\p{L}\p{N}])/u';
    }

    /** Lower case and without accents, so «Psicóloga» and «psicologa» are one word. */
    private static function fold(string $word): string
    {
        return Str::lower(Str::ascii($word));
    }

    /** @return list<string> */
    private static function givenNames(): array
    {
        if (self::$givenNames === null) {
            /** @var list<string> $names */
            $names = require dirname(__DIR__, 3).'/resources/privacy/common-given-names-pt.php';

            $names = array_values(array_unique($names));

            // Longest first, so a longer name is never half-replaced by a
            // shorter one that happens to be its prefix.
            usort($names, fn (string $left, string $right): int => mb_strlen($right) <=> mb_strlen($left));

            self::$givenNames = $names;
        }

        return self::$givenNames;
    }

    /** @return list<list<string>> */
    private static function sensitiveEntries(): array
    {
        if (self::$sensitiveEntries === null) {
            /** @var list<string> $terms */
            $terms = require dirname(__DIR__, 3).'/resources/privacy/sensitive-terms-pt.php';

            self::$sensitiveEntries = array_map(
                fn (string $term): array => array_values(array_filter(
                    explode(' ', self::fold($term)),
                    fn (string $word): bool => $word !== '',
                )),
                $terms,
            );
        }

        return self::$sensitiveEntries;
    }
}
