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
 *      result (`ClassAnalyst::hasEnoughEvidence`); a domain or the evolution is
 *      shown only with `MINIMUM_RESULTS_PER_FIGURE` results behind it. With
 *      fewer, an average is close to one child's result.
 *   3. SMALL CELLS ARE SUPPRESSED. A count of 1 or 2 travels as «menos de 3»,
 *      without its percentage. When exactly one cell of a group is suppressed,
 *      the smallest other non-zero cell of that group is withheld as well
 *      (secondary suppression): otherwise the suppressed one would come back by
 *      subtraction from the others.
 *   4. PERCENTAGES TO THE UNIT. No individual minimum or maximum is sent: an
 *      extreme is a person.
 *   5. GENERIC LABELS ONLY. Subject by `SubjectLabels`, domain by
 *      `DomainLabels` («Domínio N» unless a standard designation), period by its
 *      number, scale by its kind and size, levels by a standard mention or
 *      «Nível N». No class label, school, teacher or date.
 *   6. NO PERSISTENT IDENTIFIER. No id, ulid or key of any kind; nothing that
 *      lets two requests be linked to each other or to a class.
 *
 * NOTHING IS CALCULATED that a screen does not show. Every figure was decided by
 * `BuildClassStatistics`; this class selects, generalises, suppresses and
 * rounds percentages — the last is a disclosure rule, not a second opinion.
 */
final class ClassAnalysisContext
{
    /** Students with a result the reading needs at all (rule 2). */
    public const MINIMUM_STUDENTS_WITH_RESULT = 5;

    /** Results behind a domain or behind the evolution for it to be shown (rule 2). */
    public const MINIMUM_RESULTS_PER_FIGURE = 5;

    /** A count below this, and above zero, is suppressed (rule 3). */
    public const SMALL_CELL = 3;

    public const SUPPRESSED = 'menos de 3';

    public const WITHHELD = 'omitido (protege uma contagem pequena)';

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
        // free label (subject, domain, level, period, scale) is generalised before
        // it goes in. A map would only let an «Aluno A» the model invented come back
        // to the teacher as the name of a real student. `students` is not read.
        $context = AiContext::about(Pseudonyms::none());

        /** @var array<string, mixed> $summary */
        $summary = is_array($statistics['summary'] ?? null) ? $statistics['summary'] : [];
        /** @var array<string, mixed>|null $period */
        $period = is_array($statistics['selected_period'] ?? null) ? $statistics['selected_period'] : null;
        /** @var array<string, mixed>|null $scale */
        $scale = is_array($statistics['scale'] ?? null) ? $statistics['scale'] : null;
        /** @var array<string, mixed> $primary */
        $primary = is_array($statistics['primary'] ?? null) ? $statistics['primary'] : [];
        $bands = is_array($statistics['distribution'] ?? null) ? array_values(array_filter($statistics['distribution'], 'is_array')) : [];
        $levels = self::levelLabels($scale, $bands);

        $context
            ->add('Dados enviados', 'apenas valores agregados da turma, sem nenhuma linha por aluno')
            ->add('Disciplina', SubjectLabels::forAi($subject))
            ->add('Ano de escolaridade', $gradeLevel)
            ->add('Período em análise', self::periodLabel($period))
            ->add('Escala', self::scaleLabel($scale))
            ->add('Leitura principal', self::nullableScalar($primary['label'] ?? null));

        self::addSummary($context, $summary, $bands, $levels);
        self::addDistribution($context, $bands, $levels);
        self::addEvolution($context, is_array($statistics['evolution'] ?? null) ? $statistics['evolution'] : []);
        self::addDomains($context, $statistics['domain_statistics'] ?? []);

        return $context;
    }

    /**
     * Rule 3 for one group of counts that partition something: 0 stays 0, 1–2
     * becomes «menos de 3», and — when exactly one cell was suppressed — the
     * smallest other non-zero cell is withheld too, so no subtraction gives the
     * suppressed one back.
     *
     * @param  array<string, mixed>  $counts
     * @return array<string, array{text: string, exact: bool}>
     */
    public static function cells(array $counts): array
    {
        $cells = [];
        $suppressed = 0;

        foreach ($counts as $key => $count) {
            $value = is_numeric($count) ? (int) $count : null;

            if ($value === null) {
                continue;
            }

            if ($value > 0 && $value < self::SMALL_CELL) {
                $cells[$key] = ['text' => self::SUPPRESSED, 'exact' => false, 'value' => $value];
                $suppressed++;
            } else {
                $cells[$key] = ['text' => (string) $value, 'exact' => true, 'value' => $value];
            }
        }

        if ($suppressed === 1) {
            $smallest = null;

            foreach ($cells as $key => $cell) {
                if ($cell['exact'] && $cell['value'] > 0 && ($smallest === null || $cell['value'] < $cells[$smallest]['value'])) {
                    $smallest = $key;
                }
            }

            if ($smallest !== null) {
                $cells[$smallest] = ['text' => self::WITHHELD, 'exact' => false, 'value' => $cells[$smallest]['value']];
            }
        }

        return array_map(fn (array $cell): array => ['text' => $cell['text'], 'exact' => $cell['exact']], $cells);
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  list<array<string, mixed>>  $bands
     * @param  array<string, string>  $levels
     */
    private static function addSummary(AiContext $context, array $summary, array $bands, array $levels): void
    {
        /** @var array<string, mixed>|null $band */
        $band = is_array($summary['most_common_band'] ?? null) ? $summary['most_common_band'] : null;
        /** @var array<string, mixed> $success */
        $success = is_array($summary['success'] ?? null) ? $summary['success'] : [];

        // The total of the class is NOT sent: with the students with a result it
        // would give back the students without one, which may be a small cell. So
        // each of the two is its own group, with no secondary suppression between them.
        $results = [
            ...self::cells(['with' => $summary['students_with_result'] ?? null]),
            ...self::cells(['without' => $summary['students_without_result'] ?? null]),
        ];

        $context
            ->add('Alunos com resultado', $results['with']['text'] ?? null)
            ->add('Alunos sem resultado', $results['without']['text'] ?? null)
            ->add('Média da turma', self::nullableScalar($summary['primary_average'] ?? null));

        // The most frequent level only when it is not itself a small cell.
        if ($band !== null) {
            $count = self::countOfBand($bands, $band);

            if ($count !== null && $count >= self::SMALL_CELL) {
                $context->add('Nível mais frequente', $levels[(string) ($band['label'] ?? '')] ?? null);
            }
        }

        $succeeded = self::intOrNull($success['succeeded'] ?? null);
        $failed = self::intOrNull($success['failed'] ?? null);

        if ($succeeded !== null && $failed !== null) {
            $pair = self::cells(['succeeded' => $succeeded, 'failed' => $failed]);

            $context
                ->add('Com sucesso (alunos)', $pair['succeeded']['text'])
                ->add('Sem sucesso (alunos)', $pair['failed']['text'])
                ->add('Taxa de sucesso (%)', $pair['succeeded']['exact'] && $pair['failed']['exact'] ? self::percentage($success['rate'] ?? null) : null);
        }

        $partial = self::cells(['partial' => $summary['partial_coverage_count'] ?? null]);
        $context->add('Resultados com cobertura parcial', $partial['partial']['text'] ?? null);
    }

    /**
     * @param  list<array<string, mixed>>  $bands
     * @param  array<string, string>  $levels
     */
    private static function addDistribution(AiContext $context, array $bands, array $levels): void
    {
        if ($bands === []) {
            return;
        }

        $cells = self::cells(array_map(fn (array $band): mixed => $band['count'] ?? null, $bands));
        $lines = [];

        foreach ($bands as $index => $band) {
            if (! isset($cells[$index])) {
                continue;
            }

            $cell = $cells[$index];
            $percentage = $cell['exact'] ? self::percentage($band['percentage'] ?? null) : null;

            $lines[] = ($levels[(string) ($band['label'] ?? '')] ?? 'Nível')
                .': '.$cell['text'].' aluno(s)'
                .($percentage === null ? '' : ', '.$percentage.'%')
                .(($band['is_negative'] ?? false) === true ? ' (nível negativo)' : '');
        }

        $context->addList('Distribuição pela escala', $lines);
    }

    /**
     * @param  array<string, mixed>  $evolution
     */
    private static function addEvolution(AiContext $context, array $evolution): void
    {
        if (! array_key_exists('comparable', $evolution) || $evolution['comparable'] === null) {
            return;
        }

        if ((int) $evolution['comparable'] < self::MINIMUM_RESULTS_PER_FIGURE) {
            $context->add('Evolução', 'não mostrada (menos de '.self::MINIMUM_RESULTS_PER_FIGURE.' alunos comparáveis)');

            return;
        }

        $cells = self::cells([
            'progressed' => $evolution['progressed'] ?? null,
            'stable' => $evolution['stable'] ?? null,
            'regressed' => $evolution['regressed'] ?? null,
        ]);

        $context
            // The sum of the three below. With one of them suppressed and another
            // withheld, it gives back only the sum of those two, never either.
            ->add('Evolução: alunos comparáveis', self::nullableScalar($evolution['comparable']))
            ->add('Evolução: variação média (pontos percentuais)', self::nullableScalar($evolution['average_change'] ?? null))
            ->add('Evolução: progrediram (alunos)', $cells['progressed']['text'] ?? null)
            ->add('Evolução: mantiveram (alunos)', $cells['stable']['text'] ?? null)
            ->add('Evolução: regrediram (alunos)', $cells['regressed']['text'] ?? null);
    }

    /**
     * @param  mixed  $domains
     */
    private static function addDomains(AiContext $context, $domains): void
    {
        if (! is_array($domains)) {
            return;
        }

        $domains = DomainLabels::inStableOrder(array_filter($domains, 'is_array'));
        $labels = DomainLabels::forNames(array_map(fn (array $domain): mixed => $domain['label'] ?? null, $domains));
        $lines = [];

        foreach ($domains as $domain) {
            $label = $labels->label((string) self::nullableScalar($domain['label'] ?? null));
            $withResult = self::intOrNull($domain['students_with_result'] ?? null) ?? 0;

            if ($withResult < self::MINIMUM_RESULTS_PER_FIGURE) {
                $lines[] = $label.': menos de '.self::MINIMUM_RESULTS_PER_FIGURE.' resultados, valores não mostrados';

                continue;
            }

            $succeeded = self::intOrNull($domain['succeeded'] ?? null);
            $placed = self::intOrNull($domain['placed'] ?? null);
            $success = null;

            if ($succeeded !== null && $placed !== null) {
                $pair = self::cells(['succeeded' => $succeeded, 'failed' => max(0, $placed - $succeeded)]);
                $success = $pair['succeeded']['exact'] && $pair['failed']['exact']
                    ? self::percentage($domain['success_rate'] ?? null)
                    : null;
            }

            $without = self::cells(['without' => $domain['students_without_result'] ?? null]);

            $lines[] = $label
                .': média '.self::scalar($domain['period_average'] ?? null)
                .', acumulada '.self::scalar($domain['accumulated_average'] ?? null)
                .', evolução '.self::scalar($domain['evolution_average'] ?? null)
                .', sucesso '.($success === null ? 'não mostrado' : $success.'%')
                .', sem resultado '.($without['without']['text'] ?? 'não disponível');
        }

        $context->addList('Por domínio', $lines);
    }

    /** «Período N», by its position in the year — never the label a school typed. */
    private static function periodLabel(?array $period): ?string
    {
        $sequence = self::intOrNull($period['sequence'] ?? null);

        return $sequence === null ? null : 'Período '.$sequence;
    }

    /** The kind and size of the scale — never its name, which a school may have typed. */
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
     * @param  list<array<string, mixed>>  $bands
     * @return array<string, string>
     */
    private static function levelLabels(?array $scale, array $bands): array
    {
        $levels = [];
        $sources = [...$bands, ...(is_array($scale['bands'] ?? null) ? array_filter($scale['bands'], 'is_array') : [])];

        foreach ($sources as $band) {
            $label = trim((string) ($band['label'] ?? ''));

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

        $plain = strtolower(strtr($label, ['ã' => 'a', 'á' => 'a', 'à' => 'a', 'â' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ç' => 'c', 'Ã' => 'a', 'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'Ç' => 'c']));
        $plain = (string) preg_replace('/\s+/', ' ', $plain);

        return in_array($plain, self::STANDARD_LEVELS, true);
    }

    /**
     * @param  list<array<string, mixed>>  $bands
     * @param  array<string, mixed>  $band
     */
    private static function countOfBand(array $bands, array $band): ?int
    {
        if (isset($band['count']) && is_numeric($band['count'])) {
            return (int) $band['count'];
        }

        foreach ($bands as $candidate) {
            if (($candidate['label'] ?? null) === ($band['label'] ?? null)) {
                return self::intOrNull($candidate['count'] ?? null);
            }
        }

        return null;
    }

    /** A percentage to the unit (rule 4). Null when there is none. */
    private static function percentage(mixed $value): ?string
    {
        $plain = self::nullableScalar($value);

        return $plain === null || ! is_numeric($plain) ? null : (string) (int) round((float) $plain);
    }

    private static function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    /** For display inside a composed line: a missing figure says so. */
    private static function scalar(mixed $value): string
    {
        return self::nullableScalar($value) ?? 'não disponível';
    }

    private static function nullableScalar(mixed $value): ?string
    {
        if ($value === null || $value === '' || ! is_scalar($value) || is_bool($value)) {
            return null;
        }

        return (string) $value;
    }
}
