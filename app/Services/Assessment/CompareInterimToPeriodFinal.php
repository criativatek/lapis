<?php

namespace App\Services\Assessment;

use App\Domain\Assessment\Bc;
use App\Models\InterimAssessment;
use App\Models\SchoolClass;

/**
 * The photograph against where the period actually ended up.
 *
 * TWO SOURCES, AND NEITHER IS RECOMPUTED.
 *
 *  - the interim is READ out of its stored document. Rebuilding it would mean
 *    asking today's data what November looked like, which is the one thing the
 *    whole feature exists to avoid;
 *  - the final is the canonical read model of the period, exactly as Resultados
 *    and the Quadro Síntese show it.
 *
 * The asymmetry is deliberate and worth naming: the interim is FROZEN and the
 * final is LIVE. A period that is still open will move, and a comparison run
 * tomorrow may differ — because the end of the period changed, never because
 * the photograph did. The day Lapispro gains an official closing, persisting a
 * final snapshot beside the interim would make both sides frozen; nothing here
 * would have to change except where the second side is read from.
 *
 * The arithmetic is one subtraction, in percentage points, at the precision the
 * rest of the application reads at — and the direction is decided by the same
 * comparison BuildResultsProgression already uses, so «subiu» here and «subiu»
 * on Resultados can never mean different things.
 */
class CompareInterimToPeriodFinal
{
    public const PRECISION = BuildResultsProgression::PRECISION;

    /**
     * The first snapshot version whose `success` block counts assigned
     * classifications. Earlier ones counted calculated mentions and answer a
     * different question, so they are not placed beside a live figure.
     */
    public const OFFICIAL_RATE_FROM_VERSION = 3;

    public function __construct(
        protected BuildClassStatistics $statistics,
        protected PrimaryResultScope $scope,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function compare(SchoolClass $class, InterimAssessment $interim): array
    {
        $snapshot = $interim->snapshot;

        // The period as it stands now — no cutoff, because «final» means
        // everything that counts.
        $final = $this->statistics->for($class, $interim->academicPeriod);

        // WHICH PAIR OF FIGURES THIS COMPARISON IS ABOUT. The same rule
        // Estatística opens on, asked of the period the photograph belongs to:
        // where the profile defines continuity, the comparison is about the
        // accumulated result at both ends, and the period's own work is the
        // supplementary reading (§1, §23).
        //
        // Choosing is not computing. Both figures were already inside the
        // photograph; nothing academic is recalculated to answer this.
        $kind = $this->scope->forPeriod($class, $interim->academicPeriod);

        $students = $this->students($snapshot, $final, $kind);

        return [
            'interim' => [
                'ulid' => $interim->ulid,
                // The teacher's own name for the moment, never a label rebuilt
                // from the date (§9 of the naming decision).
                'name' => $interim->name,
                'reference_date' => $interim->reference_date->toDateString(),
                'reference_date_label' => $interim->reference_date->format('d/m/Y'),
            ],
            'period' => [
                'id' => (int) $interim->academic_period_id,
                'label' => (string) $interim->academicPeriod->label,
            ],
            'is_final_still_open' => true,
            'summary' => [
                'primary' => $this->reading(
                    $kind,
                    $snapshot['summary'] ?? [],
                    $final['summary'] ?? [],
                    'class_average',
                    'accumulated_average',
                ),
                // Null at the first moment of the year: the two figures would
                // be the same number, and showing both would invent a
                // distinction the data does not have (§16).
                'supplementary' => $kind === 'accumulated'
                    ? $this->reading('period', $snapshot['summary'] ?? [], $final['summary'] ?? [], 'class_average', 'accumulated_average')
                    : null,
                'interim_students_with_result' => $snapshot['summary']['students_with_result'] ?? 0,
                'final_students_with_result' => $final['summary']['students_with_result'] ?? 0,
            ],
            'success' => $this->success($snapshot, $final, (int) $interim->snapshot_version),
            'movement' => $this->movement($students),
            'transitions' => $this->transitions($students),
            'assigned_distribution' => $this->assignedDistributions($snapshot, $final),
            // Where the scale puts its line, for the WORDS on the cards. The
            // counts themselves come from the `is_negative` each side recorded,
            // so this changes no arithmetic — only how it is phrased (§1.13).
            'threshold' => $final['scale']['threshold'] ?? null,
            'domains' => $this->domains($snapshot, $final, $kind),
            'students' => $students,
        ];
    }

    /**
     * One reading, at both ends, with the difference between them.
     *
     * THE SNAPSHOT IS ASKED FOR A NUMBER IT ALREADY HAS. A photograph old
     * enough not to have recorded the accumulated figure says so with nulls
     * rather than being handed today's — «não disponível nesta fotografia» and
     * «não mudou» are different sentences, and rebuilding the past from the
     * present is the one thing this whole feature exists to avoid (§5).
     *
     * @param  array<string, mixed>  $interim
     * @param  array<string, mixed>  $final
     * @return array<string, mixed>
     */
    protected function reading(string $kind, array $interim, array $final, string $periodKey, string $accumulatedKey): array
    {
        $key = $kind === 'accumulated' ? $accumulatedKey : $periodKey;
        $continuous = $kind === 'accumulated';

        $before = $interim[$key] ?? null;
        $after = $final[$key] ?? null;

        return [
            'kind' => $kind,
            'label' => $continuous ? 'Desempenho acumulado' : 'Desempenho no período',
            'caption' => $continuous
                ? 'Resultado acumulado num momento e no outro'
                : 'Só os elementos realizados neste período',
            'interim_value' => $before,
            'final_value' => $after,
            'change' => $this->change($before, $after),
            'direction' => $this->direction($before, $after),
            // A photograph that never stored this figure cannot be asked for
            // it. Note the key EXISTING with a null value is a different fact:
            // that is «ninguém tinha resultado», which is a real answer.
            'is_available' => array_key_exists($key, $interim),
        ];
    }

    /**
     * The success rate at both moments.
     *
     * The interim side is READ from its document; the final side comes from the
     * live read model. A photograph taken before the block that added this
     * figure has no `success` in it at all, and says so with nulls rather than
     * with zeros — «não sabemos» and «ninguém passou» are different sentences,
     * and a snapshot is never recomputed to fill the gap (§8, §11).
     *
     * AND A v2 PHOTOGRAPH IS NOT COMPARABLE EITHER. It stored a rate under this
     * key, but that rate counted the mentions the averages landed on, and the
     * live one counts the grades the teacher gave. Same key, different
     * question — so it is declared unavailable rather than quietly placed
     * beside a number it does not answer. The document is not rewritten (§16).
     *
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $final
     * @return array<string, mixed>
     */
    protected function success(array $snapshot, array $final, int $version): array
    {
        $interim = $version >= self::OFFICIAL_RATE_FROM_VERSION
            ? ($snapshot['summary']['success'] ?? null)
            : null;
        $current = $final['summary']['success'] ?? null;

        return [
            'interim' => $interim,
            'final' => $current,
            // Percentage POINTS between the two rates, when both exist.
            'change' => $this->change($interim['rate'] ?? null, $current['rate'] ?? null),
            // «18 → 21», the counts a report will want to quote (§9, §10).
            'interim_succeeded' => $interim['succeeded'] ?? null,
            'final_succeeded' => $current['succeeded'] ?? null,
            'interim_failed' => $interim['failed'] ?? null,
            'final_failed' => $current['failed'] ?? null,
            // Older photographs predate this figure and cannot grow one.
            'interim_is_available' => $interim !== null,
        ];
    }

    /**
     * Per domain, matched by the CANONICAL id.
     *
     * The words come from the photograph — a domain renamed since is still
     * shown under the name it had — and a domain that has since left the profile
     * keeps its row rather than vanishing from its own history (§4).
     *
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $final
     * @return list<array<string, mixed>>
     */
    protected function domains(array $snapshot, array $final, string $kind): array
    {
        $finalByDomain = [];

        foreach ($final['domain_statistics'] as $row) {
            $finalByDomain[(int) $row['domain_id']] = $row;
        }

        $rows = [];

        foreach ($snapshot['domain_statistics'] ?? [] as $interimDomain) {
            $domainId = (int) $interimDomain['domain_id'];
            $finalDomain = $finalByDomain[$domainId] ?? null;
            unset($finalByDomain[$domainId]);

            $rows[] = [
                'domain_id' => $domainId,
                // Historical words first: this is a reading of the past.
                'label' => $interimDomain['label'],
                // The same rule as the class figure, applied per domain: where
                // the profile defines continuity, the domain's accumulated
                // reading is the one compared and its period figure sits
                // beside it (§8).
                'primary' => $this->reading($kind, $interimDomain, $finalDomain ?? [], 'period_average', 'accumulated_average'),
                'supplementary' => $kind === 'accumulated'
                    ? $this->reading('period', $interimDomain, $finalDomain ?? [], 'period_average', 'accumulated_average')
                    : null,
                'interim_mention' => $interimDomain['qualitative_band'] ?? null,
                'final_mention' => $finalDomain['qualitative_band'] ?? null,
                'interim_partial_coverage' => (int) ($interimDomain['partial_coverage_count'] ?? 0),
                'final_partial_coverage' => (int) ($finalDomain['partial_coverage_count'] ?? 0),
                // A domain the profile no longer has. Its history is still true.
                'only_in_interim' => $finalDomain === null,
            ];
        }

        // A domain the profile gained after the photograph was taken: it has a
        // present but no past, and saying so is better than hiding it.
        foreach ($finalByDomain as $domainId => $finalDomain) {
            $rows[] = [
                'domain_id' => (int) $domainId,
                'label' => $finalDomain['label'],
                'primary' => $this->reading($kind, [], $finalDomain, 'period_average', 'accumulated_average'),
                'supplementary' => $kind === 'accumulated'
                    ? $this->reading('period', [], $finalDomain, 'period_average', 'accumulated_average')
                    : null,
                'interim_mention' => null,
                'final_mention' => $finalDomain['qualitative_band'] ?? null,
                'interim_partial_coverage' => 0,
                'final_partial_coverage' => (int) ($finalDomain['partial_coverage_count'] ?? 0),
                'only_in_final' => true,
            ];
        }

        return $rows;
    }

    /**
     * Per student, matched by enrolment.
     *
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $final
     * @return list<array<string, mixed>>
     */
    protected function students(array $snapshot, array $final, string $kind = 'period'): array
    {
        $finalByEnrollment = [];

        foreach ($final['students'] as $row) {
            $finalByEnrollment[(int) $row['enrollment_id']] = $row;
        }

        $rows = [];

        foreach ($snapshot['students'] ?? [] as $interimStudent) {
            $enrollmentId = (int) $interimStudent['enrollment_id'];
            $finalStudent = $finalByEnrollment[$enrollmentId] ?? null;

            // The reading that answers for this student, and the one beside it.
            $primary = $this->reading(
                $kind,
                $interimStudent,
                $finalStudent ?? [],
                'weighted_average',
                'accumulated_average',
            );

            $rows[] = [
                'enrollment_id' => $enrollmentId,
                // The name as it read then, so a photograph reads like itself.
                'name' => $interimStudent['name_snapshot'],
                'class_number' => $interimStudent['class_number'],
                'primary' => $primary,
                'supplementary' => $kind === 'accumulated'
                    ? $this->reading('period', $interimStudent, $finalStudent ?? [], 'weighted_average', 'accumulated_average')
                    : null,
                // The movement counted for the class is the movement of the
                // PRIMARY reading — the comparison this page is about.
                'change' => $primary['change'],
                'direction' => $primary['direction'],
                'interim_band' => $interimStudent['band'],
                'final_band' => $finalStudent['band'] ?? null,
                'interim_coverage_warning' => (bool) ($interimStudent['coverage_warning'] ?? false),
                'final_coverage_warning' => (bool) ($finalStudent['coverage_warning'] ?? false),
                // Crossing the line is not the same as moving: a student can
                // rise six points without changing side, and fall five while
                // changing it (§1 of the movement decision).
                'transition' => $this->transitionOf(
                    $interimStudent['classification'] ?? null,
                    $finalStudent['classification'] ?? null,
                ),
                // Kept apart, as they are everywhere else: a decision, an
                // answer the student gave, and a calculated mention are three
                // different statements.
                'interim_classification' => $interimStudent['classification'] ?? null,
                'final_classification' => $finalStudent['classification'] ?? null,
                'interim_self_assessment' => $interimStudent['self_assessment'] ?? null,
                'final_self_assessment' => $finalStudent['self_assessment'] ?? null,
                'domains' => $this->studentDomains($interimStudent, $finalStudent, $kind),
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $interimStudent
     * @param  array<string, mixed>|null  $finalStudent
     * @return list<array<string, mixed>>
     */
    protected function studentDomains(array $interimStudent, ?array $finalStudent, string $kind = 'period'): array
    {
        $finalCells = [];

        foreach ($finalStudent['domains'] ?? [] as $cell) {
            $finalCells[(int) $cell['domain_id']] = $cell;
        }

        $rows = [];

        foreach ($interimStudent['domains'] ?? [] as $cell) {
            $domainId = (int) $cell['domain_id'];
            $finalCell = $finalCells[$domainId] ?? null;

            $rows[] = [
                'domain_id' => $domainId,
                'label' => $cell['label_snapshot'],
                'primary' => $this->reading($kind, $cell, $finalCell ?? [], 'weighted_average', 'accumulated_average'),
                'supplementary' => $kind === 'accumulated'
                    ? $this->reading('period', $cell, $finalCell ?? [], 'weighted_average', 'accumulated_average')
                    : null,
                'interim_mention' => $cell['mention'],
                'final_mention' => $finalCell['mention'] ?? null,
            ];
        }

        return $rows;
    }

    /**
     * Who crossed the line between the photograph and the end of the period.
     *
     * THE TEACHER'S OWN DECISIONS, at both ends. The interim side is the
     * classification the snapshot stored — status and final level as they
     * stood — and the final side is the live one. Nothing is re-derived from an
     * average, so a class whose grades were never given reports «sem
     * classificação comparável» rather than a crossing nobody decided (§15).
     *
     * Because the photograph keeps the decision it saw, reconfiguring the scale
     * next term cannot rewrite who was failing in November (§24).
     *
     * @param  list<array<string, mixed>>  $students
     * @return array<string, mixed>
     */
    protected function transitions(array $students): array
    {
        $counts = [
            'failure_to_success' => 0,
            'success_to_failure' => 0,
            'success_to_success' => 0,
            'failure_to_failure' => 0,
            'unclassified' => 0,
            'no_assigned_classification' => 0,
        ];

        foreach ($students as $student) {
            $counts[$student['transition']]++;
        }

        $comparable = $counts['failure_to_success'] + $counts['success_to_failure']
            + $counts['success_to_success'] + $counts['failure_to_failure'];

        return [
            ...$counts,
            'comparable' => $comparable,
            'percentages' => [
                'failure_to_success' => $this->percentage($counts['failure_to_success'], $comparable),
                'success_to_failure' => $this->percentage($counts['success_to_failure'], $comparable),
                'success_to_success' => $this->percentage($counts['success_to_success'], $comparable),
                'failure_to_failure' => $this->percentage($counts['failure_to_failure'], $comparable),
            ],
            'share_of_class' => [
                'unclassified' => $this->percentage($counts['unclassified'], count($students)),
                'no_assigned_classification' => $this->percentage($counts['no_assigned_classification'], count($students)),
            ],
        ];
    }

    /**
     * How many students held each level, then and now.
     *
     * MATCHED BY THE BAND'S OWN IDENTITY, so a level renamed since is still the
     * same level, and shown under the words the photograph recorded — this is a
     * reading of the past. A band that only one of the two moments knows keeps
     * its row: «era 4, já não existe» and «não havia, agora há» are both facts.
     *
     * No ranking, no ordering by size: the scale's own sequence, which is the
     * order a teacher reads a pauta in (§13).
     *
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $final
     * @return array<string, mixed>
     */
    protected function assignedDistributions(array $snapshot, array $final): array
    {
        $interim = $snapshot['assigned_distribution'] ?? null;
        $current = $final['assigned_distribution'] ?? null;

        // A photograph taken before this block existed did not record it, and
        // is never given one from today's grades (§12, §16).
        if ($interim === null) {
            return [
                'interim_is_available' => false,
                'bands' => [],
                'interim_classified' => null,
                'final_classified' => $current['classified'] ?? null,
                'interim_without_classification' => null,
                'final_without_classification' => $current['without_classification'] ?? null,
            ];
        }

        $finalBands = [];

        foreach ($current['bands'] ?? [] as $band) {
            $finalBands[(int) $band['scale_level_id']] = $band;
        }

        $rows = [];

        foreach ($interim['bands'] ?? [] as $band) {
            $id = (int) $band['scale_level_id'];
            $counterpart = $finalBands[$id] ?? null;
            unset($finalBands[$id]);

            $rows[] = [
                'scale_level_id' => $id,
                // Historical words first: the level as it read then.
                'code' => $band['code'],
                'label' => $band['label'],
                'sequence' => (int) $band['sequence'],
                'is_negative' => (bool) $band['is_negative'],
                'interim_count' => (int) $band['count'],
                'final_count' => $counterpart === null ? null : (int) $counterpart['count'],
                'change' => $counterpart === null ? null : (int) $counterpart['count'] - (int) $band['count'],
                'only_in_interim' => $counterpart === null,
            ];
        }

        foreach ($finalBands as $id => $band) {
            $rows[] = [
                'scale_level_id' => (int) $id,
                'code' => $band['code'],
                'label' => $band['label'],
                'sequence' => (int) $band['sequence'],
                'is_negative' => (bool) $band['is_negative'],
                'interim_count' => null,
                'final_count' => (int) $band['count'],
                'change' => null,
                'only_in_final' => true,
            ];
        }

        usort($rows, fn (array $first, array $second): int => $first['sequence'] <=> $second['sequence']);

        return [
            'interim_is_available' => true,
            'bands' => $rows,
            'interim_classified' => (int) ($interim['classified'] ?? 0),
            'final_classified' => $current['classified'] ?? null,
            'interim_without_classification' => (int) ($interim['without_classification'] ?? 0),
            'final_without_classification' => $current['without_classification'] ?? null,
        ];
    }

    /**
     * Which side of the scale the teacher's decision fell on, at each end.
     *
     * @param  array<string, mixed>|null  $from
     * @param  array<string, mixed>|null  $to
     */
    protected function transitionOf(?array $from, ?array $to): string
    {
        $before = $this->assignedSideOf($from);
        $after = $this->assignedSideOf($to);

        if ($before === 'none' || $after === 'none') {
            return 'no_assigned_classification';
        }

        if ($before === 'unclassified' || $after === 'unclassified') {
            return 'unclassified';
        }

        return match (true) {
            $before === 'negative' && $after === 'positive' => 'failure_to_success',
            $before === 'positive' && $after === 'negative' => 'success_to_failure',
            $before === 'negative' => 'failure_to_failure',
            default => 'success_to_success',
        };
    }

    /**
     * A classification payload — stored or live — read for its side.
     *
     * A photograph taken before this feature existed still holds the
     * classification it saw, so the same reading works on both. What it never
     * does is fall back to the proposal or to the average when nothing was
     * decided: «não foi atribuída» is the answer (§7, §15).
     *
     * @param  array<string, mixed>|null  $classification
     * @return 'positive'|'negative'|'unclassified'|'none'
     */
    protected function assignedSideOf(?array $classification): string
    {
        if ($classification === null) {
            return 'none';
        }

        if (! in_array($classification['status'] ?? null, ['confirmed', 'published'], true)) {
            return 'none';
        }

        $final = $classification['final'] ?? null;

        if ($final === null) {
            // A bare numeric decision. The snapshot did not store the scale's
            // interval, so nothing here can place it without re-reading a scale
            // that may since have moved — and that is history, not arithmetic.
            return ($classification['final_value'] ?? null) === null ? 'none' : 'unclassified';
        }

        // A photograph old enough not to have recorded the flag knows where the
        // student was, not which side the scale then called it.
        if (! array_key_exists('is_negative', $final) || $final['is_negative'] === null) {
            return 'unclassified';
        }

        return $final['is_negative'] ? 'negative' : 'positive';
    }

    protected function percentage(int $count, int $total): ?string
    {
        if ($total === 0) {
            return null;
        }

        return Bc::round(Bc::mul(Bc::div((string) $count, (string) $total), '100'), self::PRECISION, 'half_up');
    }

    /**
     * How many students moved which way.
     *
     * «Sem comparação» is its own answer and never folded into «manteve-se»: a
     * student with no result at one of the two ends did not stand still, they
     * have nothing to stand against (§37 of the statistics decision).
     *
     * @param  list<array<string, mixed>>  $students
     * @return array<string, mixed>
     */
    protected function movement(array $students): array
    {
        $counts = ['progressed' => 0, 'stable' => 0, 'regressed' => 0, 'no_comparison' => 0];
        $changes = [];

        foreach ($students as $student) {
            $counts[match ($student['direction']) {
                'up' => 'progressed',
                'down' => 'regressed',
                'flat' => 'stable',
                default => 'no_comparison',
            }]++;

            if ($student['change'] !== null) {
                $changes[] = (string) $student['change'];
            }
        }

        $total = '0';

        foreach ($changes as $change) {
            $total = Bc::add($total, Bc::of($change));
        }

        return [
            ...$counts,
            'comparable' => count($changes),
            'average_change' => $changes === []
                ? null
                : Bc::round(Bc::div($total, (string) count($changes)), self::PRECISION, 'half_up'),
        ];
    }

    /** Percentage POINTS, or nothing when either end is missing. */
    protected function change(?string $from, ?string $to): ?string
    {
        if ($from === null || $to === null) {
            return null;
        }

        return Bc::round(
            Bc::sub(
                Bc::round(Bc::of($to), self::PRECISION, 'half_up'),
                Bc::round(Bc::of($from), self::PRECISION, 'half_up'),
            ),
            self::PRECISION,
            'half_up',
        );
    }

    /** Judged at the precision that is shown, so «igual» on screen is «igual» here. */
    protected function direction(?string $from, ?string $to): ?string
    {
        if ($from === null || $to === null) {
            return null;
        }

        $comparison = Bc::compare(
            Bc::round(Bc::of($to), self::PRECISION, 'half_up'),
            Bc::round(Bc::of($from), self::PRECISION, 'half_up'),
        );

        return match (true) {
            $comparison > 0 => 'up',
            $comparison < 0 => 'down',
            default => 'flat',
        };
    }
}
