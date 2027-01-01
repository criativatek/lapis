<?php

namespace App\Services\Assessment\Ai;

use App\Support\Privacy\AiContext;
use App\Support\Privacy\DomainLabels;
use App\Support\Privacy\Pseudonyms;
use App\Support\Privacy\SubjectLabels;

/**
 * The minimum a reading of a class needs, expressed as an `AiContext` — ONLY
 * AGGREGATED VALUES OF THE CLASS, never a line about a student.
 *
 * THE RULES, and why each one is here (the three tests of anonymisation are
 * singling out, linkability and inference, judged from the side of whoever
 * receives the request):
 *
 *   1. NO STUDENT ROW. Nothing in `BuildClassStatistics::students()` is read:
 *      no value below is about one person. This removes singling out.
 *   2. FLOORS. The reading needs `MINIMUM_STUDENTS_WITH_RESULT` students with a
 *      result (`ClassAnalyst::hasEnoughEvidence`); every average below — of the
 *      class, of a domain, of the evolution — is shown only with
 *      `MINIMUM_RESULTS_PER_FIGURE` students behind IT, counted for that figure.
 *   3. SMALL CELLS COLLAPSE THEIR GROUP. A count of 1 or 2 — or a count whose
 *      complement in its group is 1 or 2 — would let the request say something
 *      about one or two children. Suppressing that cell alone is not enough: the
 *      other cells and the total give it back by subtraction. So when any cell of
 *      a group (the distribution and the success, which describe the same
 *      students; the evolution; a domain's success) is small, NO NUMBER of that
 *      group travels — only «não mostrada (há contagens pequenas)».
 *      THE SAME HOLDS ACROSS GROUPS. No two counts of this request that describe
 *      the same students may differ by 1 or 2: the «sem resultado» of the class
 *      and of every domain are one group; every total the request gives, or lets
 *      be derived (with a result, the class, each domain, the levels, the success,
 *      the evolution), is compared with every other; and the levels are compared
 *      with the success, side by side of the scale.
 *   4. PERCENTAGES TO THE UNIT. Every figure is on the 0–100 scale the read model
 *      normalises to, and travels rounded to the unit. No individual minimum or
 *      maximum is sent: an extreme is a person.
 *   5. GENERIC LABELS ONLY. Subject by `SubjectLabels`, domain by `DomainLabels`
 *      («Domínio N» unless a standard designation), period by its number, scale
 *      by its kind and size, levels by a standard mention or «Nível N», school
 *      year only as a year. No class label, school, teacher or date.
 *   6. NO PERSISTENT IDENTIFIER. No id, ulid or key of any kind; nothing that
 *      lets two requests be linked to each other or to a class.
 *
 * NOTHING IS CALCULATED that a screen does not show. Every figure was decided by
 * `BuildClassStatistics`; this class selects, generalises, withholds and rounds —
 * disclosure rules, not a second opinion. The only arithmetic is the one the
 * withholding needs (a complement), and its result never travels.
 */
final class ClassAnalysisContext
{
    /** Students with a result the reading needs at all (rule 2). */
    public const MINIMUM_STUDENTS_WITH_RESULT = 5;

    /** Students behind an average for it to be shown (rule 2). */
    public const MINIMUM_RESULTS_PER_FIGURE = 5;

    /** A count below this, and above zero, is small (rule 3). */
    public const SMALL_CELL = 3;

    public const COLLAPSED = 'não mostrada (há contagens pequenas)';

    /**
     * Qualitative mentions common to Portuguese schools. A level labelled with one
     * of these, or with a plain number, travels as it is; any other label is
     * teacher-authored text and travels as «Nível N».
     */
    private const STANDARD_LEVELS = [
        'muito insuficiente', 'insuficiente', 'suficiente', 'bom', 'muito bom', 'excelente', 'fraco',
        'nao satisfaz', 'satisfaz', 'satisfaz bem', 'satisfaz plenamente', 'nao satisfaz plenamente',
    ];

    /**
     * @param  array<string, mixed>  $statistics  exactly what `BuildClassStatistics::for()` returned.
     */
    public static function build(array $statistics, string $subject, ?string $gradeLevel): AiContext
    {
        // NO PSEUDONYM MAP, ON PURPOSE. No value below is about a student, and every
        // free label (subject, domain, level, period, scale, year) is generalised
        // before it goes in. A map would only let an «Aluno A» the model invented
        // come back to the teacher as the name of a real student. The student rows
        // of the read model are not read at all.
        $context = AiContext::about(Pseudonyms::none());

        /** @var array<string, mixed> $summary */
        $summary = is_array($statistics['summary'] ?? null) ? $statistics['summary'] : [];
        /** @var array<string, mixed>|null $period */
        $period = is_array($statistics['selected_period'] ?? null) ? $statistics['selected_period'] : null;
        /** @var array<string, mixed>|null $scale */
        $scale = is_array($statistics['scale'] ?? null) ? $statistics['scale'] : null;
        /** @var array<string, mixed> $primary */
        $primary = is_array($statistics['primary'] ?? null) ? $statistics['primary'] : [];
        /** @var list<array<string, mixed>> $bands */
        $bands = is_array($statistics['distribution'] ?? null) ? array_values(array_filter($statistics['distribution'], 'is_array')) : [];
        /** @var array<string, mixed> $success */
        $success = is_array($summary['success'] ?? null) ? $summary['success'] : [];
        $levels = self::levelLabels($scale, $bands);
        $withResult = self::intOrNull($summary['students_with_result'] ?? null);

        $domains = is_array($statistics['domain_statistics'] ?? null)
            ? DomainLabels::inStableOrder(array_filter($statistics['domain_statistics'], 'is_array'))
            : [];

        // «Sem resultado» of the class and of each domain, as ONE group: any two of
        // them 1 or 2 apart would say that 1 or 2 students lack one and not the other.
        $without = self::intOrNull($summary['students_without_result'] ?? null);
        $domainWithout = [];

        foreach ($domains as $domain) {
            if (self::domainHasFigures($domain)) {
                $domainWithout[] = self::intOrNull($domain['students_without_result'] ?? null);
            }
        }

        $coverageCollapsed = self::coverageReveals([$without, ...$domainWithout]);

        // Every total of students the request gives or lets be derived. The class
        // total (and, from it, each domain's students with a result) is only known
        // when «sem resultado» travels exact: with «menos de 3» or withheld, nothing
        // follows from it.
        $classTotal = ! $coverageCollapsed && $withResult !== null && $without !== null && ! self::isSmall($without)
            ? $withResult + $without
            : null;
        $totals = [$withResult, $classTotal];

        foreach ($classTotal === null ? [] : $domainWithout as $count) {
            $totals[] = $count === null || self::isSmall($count) ? null : $classTotal - $count;
        }

        // The distribution and the success count the same students: a small cell in
        // either collapses both, or one would give the other back.
        $bandCounts = array_map(fn (array $band): ?int => self::intOrNull($band['count'] ?? null), $bands);
        $succeeded = self::intOrNull($success['succeeded'] ?? null);
        $failed = self::intOrNull($success['failed'] ?? null);
        $onScale = self::sum($bandCounts);
        $classified = self::sum([$succeeded, $failed]);
        $negative = self::sum(array_values(array_map(
            fn (array $band): ?int => self::intOrNull($band['count'] ?? null),
            array_filter($bands, fn (array $band): bool => ($band['is_negative'] ?? false) === true),
        )));
        // The levels may count the accumulated result while the success counts the
        // grades given: the two sides of the scale must not differ by 1 or 2 either.
        $placedCollapsed = self::hasSmall($bandCounts, null) || self::hasSmall([$succeeded, $failed], null)
            || self::anySmallGap([...$totals, $onScale, $classified])
            || self::smallGap($negative, $failed)
            || self::smallGap($onScale === null || $negative === null ? null : $onScale - $negative, $succeeded);

        if (! $placedCollapsed) {
            $totals = [...$totals, $onScale, $classified];
        }

        $context
            ->add('Dados enviados', 'apenas valores agregados da turma, sem nenhuma linha por aluno')
            ->add('Disciplina', SubjectLabels::forAi($subject))
            ->add('Ano de escolaridade', self::schoolYear($gradeLevel))
            ->add('Período em análise', self::periodLabel($period))
            ->add('Escala', self::scaleLabel($scale))
            ->add('Leitura principal', self::nullableScalar($primary['label'] ?? null));

        self::addSummary($context, $summary, $success, $bands, $levels, $withResult, $placedCollapsed, $coverageCollapsed);
        self::addDistribution($context, $bands, $levels, $placedCollapsed);
        $totals[] = self::addEvolution($context, is_array($statistics['evolution'] ?? null) ? $statistics['evolution'] : [], $totals);
        self::addDomains($context, $domains, $totals, $coverageCollapsed);

        return $context;
    }

    /**
     * Whether any count of a group is small, or leaves a small complement in the
     * total it partitions (rule 3). A zero is not small: it says nothing about a
     * child. An unknown count is treated as small — the safe reading.
     *
     * @param  array<array-key, int|null>  $counts
     */
    public static function hasSmall(array $counts, ?int $total): bool
    {
        $sum = 0;

        foreach ($counts as $count) {
            if ($count === null) {
                return true;
            }

            if (self::isSmall($count)) {
                return true;
            }

            $sum += $count;
        }

        return $total !== null && self::isSmall(abs($total - $sum));
    }

    /** Two totals of the same students that differ by 1 or 2 — in either direction (rule 3). */
    public static function smallGap(?int $one, ?int $other): bool
    {
        return $one !== null && $other !== null && self::isSmall(abs($one - $other));
    }

    /**
     * Whether any two of these totals differ by 1 or 2. An unknown one is not sent
     * and compares with nothing.
     *
     * @param  array<array-key, int|null>  $totals
     */
    private static function anySmallGap(array $totals): bool
    {
        $known = array_values(array_unique(array_filter($totals, fn (?int $total): bool => $total !== null)));
        sort($known);

        for ($index = 1; $index < count($known); $index++) {
            if (self::smallGap($known[$index - 1], $known[$index])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the «sem resultado» counts, written side by side, would give a small
     * count away: two exact ones 1 or 2 apart, or a «menos de 3» next to an exact 3
     * or 4 (the difference between them is then 1 or 2).
     *
     * @param  array<array-key, int|null>  $counts
     */
    private static function coverageReveals(array $counts): bool
    {
        $known = array_filter($counts, fn (?int $count): bool => $count !== null);
        $exact = array_filter($known, fn (int $count): bool => ! self::isSmall($count));

        if (self::anySmallGap($exact)) {
            return true;
        }

        if (count($exact) === count($known)) {
            return false;
        }

        // Against «menos de 3», an exact value other than zero needs a margin that
        // holds whether the hidden count is 1 or 2.
        return array_filter($exact, fn (int $count): bool => $count > 0 && $count < 2 * self::SMALL_CELL - 1) !== [];
    }

    /**
     * @param  array<string, mixed>  $domain
     */
    private static function domainHasFigures(array $domain): bool
    {
        return (self::intOrNull($domain['students_with_result'] ?? null) ?? 0) >= self::MINIMUM_RESULTS_PER_FIGURE;
    }

    /**
     * @param  array<array-key, int|null>  $counts
     */
    private static function sum(array $counts): ?int
    {
        return in_array(null, $counts, true) || $counts === [] ? null : (int) array_sum($counts);
    }

    public static function isSmall(int $count): bool
    {
        return $count > 0 && $count < self::SMALL_CELL;
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $success
     * @param  list<array<string, mixed>>  $bands
     * @param  array<string, string>  $levels
     */
    private static function addSummary(AiContext $context, array $summary, array $success, array $bands, array $levels, ?int $withResult, bool $placedCollapsed, bool $coverageCollapsed): void
    {
        /** @var array<string, mixed>|null $band */
        $band = is_array($summary['most_common_band'] ?? null) ? $summary['most_common_band'] : null;
        $without = self::intOrNull($summary['students_without_result'] ?? null);
        $partial = self::intOrNull($summary['partial_coverage_count'] ?? null);

        // The total of the class is NOT sent: with the students with a result it
        // would give back the students without one.
        $context
            ->add('Alunos com resultado', $withResult === null ? null : (string) $withResult)
            ->add('Alunos sem resultado', $coverageCollapsed ? self::COLLAPSED : self::count($without, null))
            ->add('Média da turma', $withResult !== null && $withResult >= self::MINIMUM_RESULTS_PER_FIGURE ? self::rounded($summary['primary_average'] ?? null) : null);

        // The most frequent level only when the distribution itself travels: with it
        // collapsed, its presence (or its absence, on a tie) would say something about
        // the counts that were withheld.
        if ($band !== null && ! $placedCollapsed) {
            $count = self::countOfBand($bands, $band);

            if ($count !== null && $count >= self::SMALL_CELL) {
                $context->add('Nível mais frequente', $levels[(string) ($band['label'] ?? '')] ?? null);
            }
        }

        if ($placedCollapsed) {
            $context->add('Sucesso', self::COLLAPSED);
        } elseif (isset($success['succeeded'], $success['failed'])) {
            $context
                ->add('Com sucesso (alunos)', (string) (int) $success['succeeded'])
                ->add('Sem sucesso (alunos)', (string) (int) $success['failed'])
                ->add('Taxa de sucesso (%)', self::rounded($success['rate'] ?? null));
        }

        $context->add('Resultados com cobertura parcial', self::count($partial, $withResult));
    }

    /**
     * @param  list<array<string, mixed>>  $bands
     * @param  array<string, string>  $levels
     */
    private static function addDistribution(AiContext $context, array $bands, array $levels, bool $collapsed): void
    {
        if ($bands === []) {
            return;
        }

        if ($collapsed) {
            $context->add('Distribuição pela escala', self::COLLAPSED);

            return;
        }

        $context->addList('Distribuição pela escala', array_map(
            fn (array $band): string => ($levels[(string) ($band['label'] ?? '')] ?? 'Nível')
                .': '.(int) ($band['count'] ?? 0).' aluno(s)'
                .(($percentage = self::rounded($band['percentage'] ?? null)) === null ? '' : ', '.$percentage.'%')
                .(($band['is_negative'] ?? false) === true ? ' (nível negativo)' : ''),
            $bands,
        ));
    }

    /**
     * @param  array<string, mixed>  $evolution
     * @param  array<array-key, int|null>  $totals  the totals already in the request.
     * @return int|null the comparable students, when that total travels.
     */
    private static function addEvolution(AiContext $context, array $evolution, array $totals): ?int
    {
        if (! array_key_exists('comparable', $evolution) || $evolution['comparable'] === null) {
            return null;
        }

        $comparable = (int) $evolution['comparable'];

        if ($comparable === 0) {
            $context->add('Evolução', 'sem comparação com o período anterior');

            return null;
        }

        if ($comparable < self::MINIMUM_RESULTS_PER_FIGURE) {
            $context->add('Evolução', 'não mostrada (menos de '.self::MINIMUM_RESULTS_PER_FIGURE.' alunos comparáveis)');

            return null;
        }

        $counts = [
            self::intOrNull($evolution['progressed'] ?? null),
            self::intOrNull($evolution['stable'] ?? null),
            self::intOrNull($evolution['regressed'] ?? null),
        ];
        // Its own cells, and the comparable students against every other total.
        if (self::hasSmall($counts, null) || self::anySmallGap([...$totals, $comparable])) {
            $context->add('Evolução', self::COLLAPSED);

            return null;
        }

        $context
            ->add('Evolução: alunos comparáveis', (string) $comparable)
            ->add('Evolução: variação média (pontos percentuais)', self::rounded($evolution['average_change'] ?? null))
            ->add('Evolução: progrediram (alunos)', (string) $counts[0])
            ->add('Evolução: mantiveram (alunos)', (string) $counts[1])
            ->add('Evolução: regrediram (alunos)', (string) $counts[2]);

        return $comparable;
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $domains  in their stable order.
     * @param  array<array-key, int|null>  $totals  the class totals already in the request.
     */
    private static function addDomains(AiContext $context, array $domains, array $totals, bool $coverageCollapsed): void
    {
        if ($domains === []) {
            return;
        }

        $labels = DomainLabels::forNames(array_map(fn (array $domain): mixed => $domain['label'] ?? null, $domains));
        $lines = [];

        // A success rate carries the students it is over: in a small class the
        // percentage alone can give that number. It travels only when it is not 1 or
        // 2 away from any total — and, across domains, all of them or none.
        $successRows = [];

        foreach ($domains as $index => $domain) {
            $succeeded = self::intOrNull($domain['succeeded'] ?? null);
            $placed = self::intOrNull($domain['placed'] ?? null);

            if (self::domainHasFigures($domain) && $succeeded !== null && $placed !== null
                && $placed >= self::MINIMUM_RESULTS_PER_FIGURE && ! self::hasSmall([$succeeded], $placed)
                && ! self::anySmallGap([...$totals, $placed])) {
                $successRows[$index] = $placed;
            }
        }

        if (self::anySmallGap($successRows)) {
            $successRows = [];
        }

        foreach ($domains as $index => $domain) {
            $label = $labels->label((string) self::nullableScalar($domain['label'] ?? null));
            if (! self::domainHasFigures($domain)) {
                $lines[] = $label.': menos de '.self::MINIMUM_RESULTS_PER_FIGURE.' resultados, valores não mostrados';

                continue;
            }

            // Each figure needs its own students behind it (rule 2), counted for it.
            $accumulated = self::intOrNull($domain['accumulated_students_with_result'] ?? null) ?? 0;
            $comparable = self::intOrNull($domain['evolution_comparable_count'] ?? null) ?? 0;
            $without = self::intOrNull($domain['students_without_result'] ?? null);
            $success = isset($successRows[$index]) ? self::rounded($domain['success_rate'] ?? null) : null;

            $lines[] = $label
                .': média '.(self::rounded($domain['period_average'] ?? null) ?? 'não disponível')
                .', acumulada '.($accumulated >= self::MINIMUM_RESULTS_PER_FIGURE ? (self::rounded($domain['accumulated_average'] ?? null) ?? 'não disponível') : 'não mostrada')
                .', evolução '.($comparable >= self::MINIMUM_RESULTS_PER_FIGURE ? (self::rounded($domain['evolution_average'] ?? null) ?? 'não disponível') : 'não mostrada')
                .', sucesso '.($success === null ? 'não mostrado' : $success.'%')
                .', sem resultado '.($coverageCollapsed ? self::COLLAPSED : (self::count($without, null) ?? 'não disponível'));
        }

        $context->addList('Por domínio', $lines);
    }

    /**
     * A count that is small travels as «menos de 3», and one whose complement in
     * `$total` is small is not sent at all (its complement would be the small one).
     */
    private static function count(?int $count, ?int $total): ?string
    {
        if ($count === null) {
            return null;
        }

        if (self::isSmall($count)) {
            return 'menos de '.self::SMALL_CELL;
        }

        if ($total !== null && self::isSmall($total - $count)) {
            return null;
        }

        return (string) $count;
    }

    /** The school year only as a year («7.º ano»); anything else a school typed does not travel. */
    private static function schoolYear(?string $gradeLevel): ?string
    {
        if ($gradeLevel === null || preg_match('/^\s*(\d{1,2})\s*(?:\.?\s*[ºo°])?\s*(?:ano)?\s*$/iu', $gradeLevel, $match) !== 1) {
            return null;
        }

        $year = (int) $match[1];

        return $year >= 1 && $year <= 12 ? $year.'.º ano' : null;
    }

    /**
     * «Período N», by its position in the year — never the label a school typed.
     *
     * @param  array<string, mixed>|null  $period
     */
    private static function periodLabel(?array $period): ?string
    {
        $sequence = self::intOrNull($period['sequence'] ?? null);

        return $sequence === null ? null : 'Período '.$sequence;
    }

    /**
     * The kind and size of the scale — never its name, which a school may have typed.
     *
     * @param  array<string, mixed>|null  $scale
     */
    private static function scaleLabel(?array $scale): ?string
    {
        if ($scale === null) {
            return null;
        }

        $levels = is_array($scale['bands'] ?? null) ? count($scale['bands']) : 0;

        return match ((string) ($scale['kind'] ?? '')) {
            'level' => 'de níveis'.($levels > 0 ? ', com '.$levels.' níveis' : ''),
            'numeric' => 'numérica',
            'percentage' => 'percentual, de 0 a 100',
            default => null,
        };
    }

    /**
     * Each level label as it may travel: a plain number or a standard mention as
     * it is, anything else as «Nível N» by its sequence.
     *
     * @param  array<string, mixed>|null  $scale
     * @param  list<array<string, mixed>>  $bands
     * @return array<string, string>
     */
    private static function levelLabels(?array $scale, array $bands): array
    {
        $levels = [];
        $scaleBands = is_array($scale['bands'] ?? null) ? array_values(array_filter($scale['bands'], 'is_array')) : [];

        foreach ([...$bands, ...$scaleBands] as $band) {
            $label = trim((string) self::nullableScalar($band['label'] ?? null));

            if ($label === '' || isset($levels[$label])) {
                continue;
            }

            $sequence = self::intOrNull($band['sequence'] ?? null);
            $levels[$label] = self::isStandardLevel($label) ? $label : 'Nível '.($sequence ?? '?');
        }

        return $levels;
    }

    private static function isStandardLevel(string $label): bool
    {
        if (preg_match('/^\d{1,3}$/', $label) === 1) {
            return true;
        }

        $plain = mb_strtolower($label);
        $plain = strtr($plain, ['ã' => 'a', 'á' => 'a', 'à' => 'a', 'â' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ç' => 'c']);
        $plain = (string) preg_replace('/\s+/', ' ', $plain);

        return in_array($plain, self::STANDARD_LEVELS, true);
    }

    /**
     * @param  list<array<string, mixed>>  $bands
     * @param  array<string, mixed>  $band
     */
    private static function countOfBand(array $bands, array $band): ?int
    {
        if (is_numeric($band['count'] ?? null)) {
            return (int) $band['count'];
        }

        foreach ($bands as $candidate) {
            if (($candidate['label'] ?? null) === ($band['label'] ?? null)) {
                return self::intOrNull($candidate['count'] ?? null);
            }
        }

        return null;
    }

    /** A figure on the 0–100 scale, to the unit (rule 4). Null when there is none. */
    private static function rounded(mixed $value): ?string
    {
        $plain = self::nullableScalar($value);

        return $plain === null || ! is_numeric($plain) ? null : (string) (int) round((float) $plain);
    }

    private static function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private static function nullableScalar(mixed $value): ?string
    {
        if ($value === null || $value === '' || ! is_scalar($value) || is_bool($value)) {
            return null;
        }

        return (string) $value;
    }
}
