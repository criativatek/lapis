<?php

namespace App\Services\Progress\Ai\Results;

use App\Services\Ai\Structured\SectionedAnswer;

/**
 * Turns the engine's answer into a reading, and removes what may not be shown.
 *
 * A SENTENCE THAT BREAKS A RULE IS DROPPED, NOT REWRITTEN. What is checked:
 *  - every number is one the application sent (the engine calculates nothing);
 *  - progress and «to consolidate» cite at least one real fact, and progress
 *    cites a rise — a fall presented as progress is dropped;
 *  - no character, ability, family, health, referral, retention or grading
 *    language anywhere;
 *  - no cause in the descriptive blocks, and no trend without three moments.
 *
 * A word list is a floor, not a proof: the teacher still reads, edits or
 * discards, and nothing here is saved.
 */
class IndividualResultsParser
{
    public const MAX_POINTS = 3;

    private const LABELS = ['SINTESE', 'PROGRESSOS', 'CONSOLIDAR', 'ESTRATEGIAS'];

    /** Never, in any block. */
    private const FORBIDDEN = '/\b(personalidade|car[aá]cter|intelig\w+|capacidades?|capaz|incapaz|motiva\w+|desmotiv\w+|interess[ae]\w*|desinteress\w*|esfor[cç]\w+|maturidade|imatur\w+|pregui\w+|desaten\w+|distra[ií]\w+|concentra[cç]\w+|comportamento|fam[ií]lia\w*|encarregad\w+ de educa[cç][aã]o (deve|tem)|socioecon\w+|sa[uú]de|diagn[oó]stic\w*|ansiedade|ansios\w+|autis\w+|phda|tdah|psicopedag\w+|medidas? (seletivas?|adicionais|adicional|universais|universal|de suporte|de apoio)|apoio (especializado|educativo)|educa[cç][aã]o especial|nota (de )?\d+|n[ií]vel \d+|dislexi\w+|discalculi\w+|d[eé]fice|hiperativ\w+|perturba\w+|psic[oó]log\w+|encaminh\w+|reten[cç][aã]o|retid[oa]|reprov\w+|transita\w*|passar de ano|nota final|classifica[cç][aã]o (final|proposta|de \d)|atribuir (um|o)? ?n[ií]vel)\b/iu';

    /** Not in the descriptive blocks: a coincidence is never a cause. */
    private const CAUSE = '/\b(porque|devido a[os]?|gra[cç]as a[os]?|por causa|em consequ[eê]ncia|resultou de)\b/iu';

    private const TREND = '/\b(tend[eê]ncia|consistente\w*|de forma cont[ií]nua|sempre a (subir|descer))\b/iu';

    public static function parse(string $text, ResultsEvidence $evidence): ?IndividualResultsAnalysis
    {
        $answer = SectionedAnswer::parse($text, self::LABELS);
        $numbers = self::numbers(implode("\n", [...array_values($evidence->facts), ...$evidence->limitations]));
        $withheld = 0;

        $sentences = preg_split('/(?<=[.!?])\s+/u', $answer->paragraph('SINTESE'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $kept = [];

        foreach ($sentences as $sentence) {
            [$clean] = self::citations($sentence, $evidence);

            if ($clean !== '' && self::allowed($clean, $numbers, $evidence, descriptive: true)) {
                $kept[] = $clean;
            } else {
                $withheld++;
            }
        }

        if ($kept === []) {
            return null;
        }

        $cited = function (string $label, bool $permitted, bool $needsRise = false) use ($answer, $evidence, $numbers, &$withheld): array {
            $lines = [];

            foreach ($answer->points($label, self::MAX_POINTS) as $point) {
                [$clean, $facts] = self::citations($point, $evidence);

                if ($clean === '' || preg_match('/^nenhum\w*\.?$/iu', $clean) === 1) {
                    continue;
                }

                if (! $permitted || $facts === [] || ($needsRise && ! self::citesRise($facts, $evidence))
                    || ! self::allowed($clean, $numbers, $evidence, descriptive: true)) {
                    $withheld++;

                    continue;
                }

                $lines[] = ['text' => $clean, 'facts' => $facts];
            }

            return $lines;
        };

        $strategies = [];

        foreach ($answer->points('ESTRATEGIAS', self::MAX_POINTS) as $point) {
            [$clean] = self::citations($point, $evidence);

            if ($clean === '') {
                continue;
            }

            if (! self::allowed($clean, $numbers, $evidence, descriptive: false)) {
                $withheld++;

                continue;
            }

            $strategies[] = $clean;
        }

        $progress = $cited('PROGRESSOS', $evidence->allowsProgress(), needsRise: true);
        $toConsolidate = $cited('CONSOLIDAR', true);

        return new IndividualResultsAnalysis(
            summary: implode(' ', $kept),
            progress: $progress,
            toConsolidate: $toConsolidate,
            strategies: $strategies,
            withheld: $withheld,
        );
    }

    /** @param  list<string>  $facts */
    private static function citesRise(array $facts, ResultsEvidence $evidence): bool
    {
        foreach ($facts as $id) {
            if (preg_match('/\bsubiu\b|subida consistente/u', $evidence->facts[$id]) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The sentence without its «[F2, F5]» marks, and the marks that exist.
     *
     * @return array{string, list<string>}
     */
    private static function citations(string $line, ResultsEvidence $evidence): array
    {
        preg_match_all('/\bF\d+\b/u', $line, $matches);

        $facts = array_values(array_unique(array_filter(
            $matches[0],
            fn (string $id): bool => isset($evidence->facts[$id]),
        )));

        $clean = (string) preg_replace('/\s*[\[(]\s*F\d+(?:\s*[,;e]\s*F\d+)*\s*[\])]/u', '', $line);

        return [trim((string) preg_replace('/\s+([.,;:])/u', '$1', $clean)), $facts];
    }

    /**
     * @param  array<string, true>  $numbers
     */
    private static function allowed(string $sentence, array $numbers, ResultsEvidence $evidence, bool $descriptive): bool
    {
        if (preg_match(self::FORBIDDEN, $sentence) === 1) {
            return false;
        }

        if ($descriptive && preg_match(self::CAUSE, $sentence) === 1) {
            return false;
        }

        if ($descriptive && ! $evidence->allowsTrend() && preg_match(self::TREND, $sentence) === 1) {
            return false;
        }

        foreach (array_keys(self::numbers($sentence)) as $number) {
            if (isset($numbers[$number])) {
                continue;
            }

            // A suggestion may count small things («dois problemas por quinzena»); it may not invent a figure.
            $small = ! $descriptive
                && ctype_digit((string) $number) && (int) $number <= 10
                && preg_match('/\b'.$number.'\s*(%|pontos)/u', $sentence) !== 1;

            if (! $small) {
                return false;
            }
        }

        return true;
    }

    /**
     * The figures written in a text, in one spelling («61,0» and «61» are the
     * same). The number that only names a moment, a domain, a learning, an
     * element or a fact is not a figure.
     *
     * @return array<string, true>
     */
    private static function numbers(string $text): array
    {
        $text = (string) preg_replace([ResultsEvidence::REFERENCES, '/\bF\d+\b|\b\d{1,2}\.º/u'], ' ', $text);

        preg_match_all('/\d+(?:[.,]\d+)?/u', $text, $matches);

        $numbers = [];

        foreach ($matches[0] as $number) {
            $plain = str_replace(',', '.', $number);
            $plain = str_contains($plain, '.') ? rtrim(rtrim($plain, '0'), '.') : $plain;
            $numbers[$plain] = true;
        }

        return $numbers;
    }
}
