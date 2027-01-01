<?php

namespace App\Services\Progress\Ai\Results;

use App\Services\Ai\Structured\SectionedAnswer;

/**
 * Turns the engine's answer into a reading, and removes what may not be shown.
 *
 * A SENTENCE THAT BREAKS A RULE IS DROPPED, NOT REWRITTEN, and only that
 * sentence: the answer is refused only when nothing at all survives. What is
 * checked:
 *  - every figure is one the application sent (the engine calculates nothing);
 *  - progress and «to consolidate» cite at least one real fact;
 *  - a rise or a fall is only claimed where a fact shows it, about the same
 *    result; without two comparable moments nothing is said to have changed;
 *  - no character or attitude, no diagnosis or referral, no passing or failing,
 *    no grade, no family, and no ranking against classmates;
 *  - no cause in the descriptive blocks, and no trend without three moments.
 *
 * A word list is a floor, not a proof: the teacher still reads, edits or
 * discards, and nothing here is saved.
 */
class IndividualResultsParser
{
    public const MAX_POINTS = 3;

    private const LABELS = ['SINTESE', 'PROGRESSOS', 'CONSOLIDAR', 'ESTRATEGIAS'];

    /** Never, in any block. One expression per family of things this reading does not say. */
    private const FORBIDDEN = [
        // Character, attitude, ability, behaviour.
        '/\b(personalidade|car[aá]cter|atitude\w*|postura|passiv[oa]\w*|intelig\w+|capaz\w*|incapa\w+|capacidades?(?! f[ií]sicas)|motiva\w+|desmotiv\w+|interess\w+|desinteress\w+|esfor[cç]\w*|empenh\w+|maturidade|imatur\w+|pregui\w+|autonom\w+|desaten\w+|distra[ií]\w+|concentra[cç]\w+|comportament\w+|indisciplin\w+|confian[cç]a|inseguran[cç]a|insegur[oa]|(mais|pouca|falta de) aten[cç][aã]o|aten[cç][aã]o (na|nas|em) aulas?|nas aulas|participa (pouco|mais|ativamente))\b/iu',
        // Health, diagnosis, support and referral.
        '/\b(diagn[oó]stic\w*|dislexi\w+|discalculi\w+|disortografi\w+|d[eé]fice|hiperativ\w+|perturba\w+|ansiedade|ansios\w+|autis\w+|phda|tdah|psic[oó]log\w+|psicopedag\w+|terapi\w+|terapeut\w+|m[eé]dic[oa]s?|consulta (m[eé]dica|de \w+)|sa[uú]de|encaminh\w+|referenci(ar|a[cç][aã]o|ad[oa]s?)|sinaliz\w+|emaei|equipa multidisciplinar|dificuldades? (de aprendizagem|espec[ií]fic[a]s?)|necessidades? (educativas?|espec[ií]fic[a]s?)|medidas? (seletivas?|adicionais|adicional|universais|universal|de suporte|de apoio)|apoio (especializado|educativo|tutorial)|educa[cç][aã]o especial)\b/iu',
        // Family and social context.
        '/\b(fam[ií]lia\w*|encarregad[oa]s? de educa[cç][aã]o (deve|devem|tem|t[eê]m|precisa\w*)|os pais|socioecon\w+)\b/iu',
        // Passing, failing, and grades.
        '/\b(reten[cç][aã]o|retid[oa]|reprov\w+|aprova[cç][aã]o|aprovad[oa]|transit\w+|passar de ano|chumb\w+|em risco|nota final|nota (de )?(um|dois|tr[eê]s|quatro|cinco|\d+)|n[ií]vel (um|dois|tr[eê]s|quatro|cinco|\d+)|classifica[cç][aã]o (final|proposta|de \d)|atribuir (um|o)? ?n[ií]vel)\b/iu',
        // Ranking against other students.
        '/\b(colegas?|(restantes|outros|demais) alunos|(fim|topo|fundo) da turma|(melhor|pior)(es)? (aluno|da turma)|ranking|posi[cç][aã]o (na|em rela[cç][aã]o))\b/iu',
    ];

    /** Not in the descriptive blocks: a coincidence is never a cause. */
    private const CAUSE = '/\b(porque|devido a[os]?|gra[cç]as a[os]?|por causa|em consequ[eê]ncia|resultou de)\b/iu';

    private const TREND = '/\b(tend[eê]ncia|consistente\w*|de forma cont[ií]nua|sempre a (subir|descer))\b/iu';

    private const RISE = '/\b(subiu|subiram|subida|progred\w+|progresso\w*|melhorou|melhoraram|(?<!de )melhoria|aumentou|recuperou|a subir|a melhorar)\b/iu';

    private const FALL = '/\b(desceu|desceram|descida|regred\w+|regress\w+|piorou|pioraram|agrav\w+|baixou|baixaram|diminuiu|queda|a descer|a piorar)\b/iu';

    /** Any statement that something changed: needs two comparable moments. */
    private const CHANGE = '/\b(evolu\w+)\b/iu';

    /** In a suggestion only what claims a change already happened. */
    private const HAPPENED = '/\b(melhorou|progrediu|subiu|desceu|regrediu|piorou|evoluiu|houve (um[a]? )?(regress|progress|melhori|evolu)\w*)\b/iu';

    public static function parse(string $text, ResultsEvidence $evidence): ?IndividualResultsAnalysis
    {
        // Bold or heading marks around a label («**SÍNTESE:**») are not part of it.
        $answer = SectionedAnswer::parse((string) preg_replace('/[*_#`]+/u', '', $text), self::LABELS);
        $numbers = self::numbers(implode("\n", [...array_values($evidence->facts), ...$evidence->limitations]), $evidence);
        $withheld = 0;
        $kept = [];

        foreach (preg_split('/(?<=[.!?])\s+/u', $answer->paragraph('SINTESE'), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $sentence) {
            [$clean] = self::citations($sentence, $evidence);

            if ($clean !== '' && self::allowed($clean, $numbers, $evidence, descriptive: true)) {
                $kept[] = $clean;
            } else {
                $withheld++;
            }
        }

        $cited = function (string $label, bool $permitted, bool $progress = false) use ($answer, $evidence, $numbers, &$withheld): array {
            $lines = [];

            foreach ($answer->points($label, self::MAX_POINTS) as $point) {
                [$clean, $facts] = self::citations($point, $evidence);

                if ($clean === '' || preg_match('/^nenhum\w*\.?$/iu', $clean) === 1) {
                    continue;
                }

                if (! $permitted || $facts === [] || ($progress && ! self::isProgress($clean, $facts, $evidence))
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

        $progress = $cited('PROGRESSOS', $evidence->allowsProgress(), progress: true);
        $toConsolidate = $cited('CONSOLIDAR', true);

        if ($kept === [] && $progress === [] && $toConsolidate === [] && $strategies === []) {
            return null;
        }

        return new IndividualResultsAnalysis(
            summary: implode(' ', $kept),
            progress: $progress,
            toConsolidate: $toConsolidate,
            strategies: $strategies,
            withheld: $withheld,
        );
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

        // The codes are the application's bookkeeping and never reach the screen.
        $clean = (string) preg_replace(['/\s*[\[(][^\])]*\bF\d+\b[^\])]*[\])]/u', '/\s*\bF\d+\b/u'], '', $line);

        return [trim((string) preg_replace('/\s+([.,;:])/u', '$1', $clean)), $facts];
    }

    /**
     * The results a sentence names, among the ones the facts are about.
     *
     * @return list<string>
     */
    private static function subjects(string $sentence, ResultsEvidence $evidence): array
    {
        $named = [];

        foreach (array_keys($evidence->facts) as $id) {
            $subject = $evidence->subjectOf($id);

            if ($subject === null) {
                continue;
            }

            $needle = $subject === BuildResultsEvidence::OVERALL ? 'global' : $subject;

            if (preg_match('/(?<![\p{L}\d])'.preg_quote($needle, '/').'(?![\p{L}\d])/iu', $sentence) === 1) {
                $named[$subject] = true;
            }
        }

        return array_keys($named);
    }

    /**
     * Whether the facts show a movement in this direction, for one result or for any.
     *
     * @param  list<string>  $ids
     */
    private static function shows(array $ids, ResultsEvidence $evidence, ?string $subject, bool $rise): bool
    {
        $pattern = $rise ? '/\bsubiu \d|subida consistente/u' : '/\bdesceu \d|descida consistente/u';

        foreach ($ids as $id) {
            if (($subject === null || $evidence->subjectOf($id) === $subject) && preg_match($pattern, $evidence->facts[$id]) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Progress cites a rise of what it talks about, and no fall of it.
     *
     * @param  list<string>  $facts
     */
    private static function isProgress(string $sentence, array $facts, ResultsEvidence $evidence): bool
    {
        if (preg_match(self::FALL, $sentence) === 1) {
            return false;
        }

        foreach (self::subjects($sentence, $evidence) ?: [null] as $subject) {
            if (! self::shows($facts, $evidence, $subject, rise: true) || self::shows($facts, $evidence, $subject, rise: false)) {
                return false;
            }
        }

        return true;
    }

    private static function coherent(string $sentence, ResultsEvidence $evidence): bool
    {
        $all = array_keys($evidence->facts);

        foreach ([[self::RISE, true], [self::FALL, false]] as [$pattern, $rise]) {
            if (preg_match($pattern, $sentence) !== 1) {
                continue;
            }

            foreach (self::subjects($sentence, $evidence) ?: [null] as $subject) {
                if (! self::shows($all, $evidence, $subject, $rise)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param  array<string, true>  $numbers
     */
    private static function allowed(string $sentence, array $numbers, ResultsEvidence $evidence, bool $descriptive): bool
    {
        foreach (self::FORBIDDEN as $pattern) {
            if (preg_match($pattern, $sentence) === 1) {
                return false;
            }
        }

        if ($descriptive) {
            if (preg_match(self::CAUSE, $sentence) === 1
                || (! $evidence->allowsTrend() && preg_match(self::TREND, $sentence) === 1)
                || (! $evidence->mentionsClass() && preg_match('/\bturma\b/iu', $sentence) === 1)
                || ! self::coherent($sentence, $evidence)) {
                return false;
            }
        }

        if (! $evidence->allowsProgress()) {
            $changed = $descriptive
                ? [self::RISE, self::FALL, self::CHANGE]
                : [self::HAPPENED];

            foreach ($changed as $pattern) {
                if (preg_match($pattern, $sentence) === 1) {
                    return false;
                }
            }
        }

        foreach (array_keys(self::numbers($sentence, $evidence)) as $number) {
            if (isset($numbers[$number])) {
                continue;
            }

            // A suggestion may count small things («2 problemas por quinzena»); it may not invent a figure.
            $small = ! $descriptive
                && ctype_digit((string) $number) && (int) $number <= 10
                && preg_match('/\b'.$number.'\s*(%|pontos|por cento|em cem|valores)/iu', $sentence) !== 1;

            if (! $small) {
                return false;
            }
        }

        return true;
    }

    /**
     * The figures written in a text, in one spelling («61,0» and «61» are the
     * same). A number that only names a moment, a domain, a learning, an element,
     * a fact or a school year is not a figure.
     *
     * @return array<string, true>
     */
    private static function numbers(string $text, ResultsEvidence $evidence): array
    {
        $text = (string) preg_replace('/\bF\d+\b|\b\d{1,2}\.º/u', ' ', $evidence->withoutReferences($text));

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
