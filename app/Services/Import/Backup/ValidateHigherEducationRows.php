<?php

namespace App\Services\Import\Backup;

use App\Domain\HigherEducation\DecimalString;
use App\Models\HigherEducationGridCell;
use App\Models\HigherEducationGridStudent;
use App\Models\HigherEducationScoreEvent;
use App\Models\InstrumentItem;
use App\Models\InstrumentStudentComment;
use Illuminate\Support\Str;

/**
 * Schema v55/v56 (Ensino Superior) — the shape and the COHERENCE of the five
 * collections (v56 adds the sixth, `higher_education_score_events`, and the regime `revision`) of the higher education module in a backup: `higher_education_regimes`,
 * `higher_education_components`, `higher_education_component_scores`,
 * `higher_education_improvements` and `higher_education_exam_attempts`.
 *
 * The limits are the ones the module itself enforces (the migrations and the Form Requests /
 * Actions that write the same data): a regime per class, at most six components per regime whose
 * weights add up to 100 %, a score never above the component's maximum, an absence never with a
 * score, portfolio points only where the component admits them and never above the regime's cap
 * or the score, an improvement within the regime's maximum and always justified, an exam score
 * within the regime's maximum.
 *
 * A malformed, repeated or incoherent row is set aside with a fixed sentence that NEVER repeats a
 * value: the rows are results of students. A regime whose components do not add up to 100 % is
 * set aside whole, with its components, and whatever hangs from it is then left without a
 * parent. Absent in a backup ≤54 ⇒ nothing, never an error.
 */
final class ValidateHigherEducationRows
{
    private const REGIMES = 'higher_education_regimes';

    private const COMPONENTS = 'higher_education_components';

    private const SCORES = 'higher_education_component_scores';

    private const IMPROVEMENTS = 'higher_education_improvements';

    private const ATTEMPTS = 'higher_education_exam_attempts';

    private const EVENTS = 'higher_education_score_events';

    /** Schema v58. */
    private const CORRECTIONS = 'higher_education_corrections';

    /** Schema v59. */
    private const GRIDS = 'higher_education_grids';

    private const CORRECTION_KINDS = ['student', 'enrollment', 'unit'];

    private const CORRECTION_FIELDS = ['name', 'number', 'status', 'status_reason', 'code', 'label'];

    /**
     * O mais que a aplicação aceita num texto livre destas tabelas (SaveClassificationsRequest, o motivo da decisão): 2000
     * caracteres. A coluna é TEXT (65 535 bytes) e o valor fica cifrado (~1,4×, e até 4 bytes por carácter): um limite
     * maior aceitava na pré-visualização o que a base de dados recusaria ao confirmar («Data too long»).
     */
    private const MAX_TEXT = 2000;

    /**
     * Schema v56 — the actions the history knows, by subject (SaveHigherEducationClassifications,
     * ConcludeImprovementRecords, SaveHigherEducationExamAttempt, RecordConsideredExamAttempt) and
     * `imported`, the line a restore of a backup ≤55 writes for a cell that had no history.
     */
    private const EVENT_ACTIONS = [
        'score' => ['recorded', 'corrected', 'marked_absent', 'absence_cancelled', 'cleared', 'imported'],
        'improvement' => ['improvement_recorded', 'improvement_corrected', 'improvement_cleared', HigherEducationScoreEvent::ACTION_IMPROVEMENT_BULK_ZERO, 'imported'],
        'exam' => ['exam_recorded', 'exam_corrected', 'exam_annulled', 'exam_restored', 'imported'],
        'exam_decision' => ['exam_considered'],
    ];

    /** The most components a regime may have (SaveRegimeRequest). */
    private const MAX_COMPONENTS = 6;

    private const SCORE_STATUSES = ['recorded', 'absent', 'alternative'];

    private const ATTEMPT_STATUSES = ['recorded', 'absent', 'annulled'];

    private const SEASONS = ['normal', 'appeal', 'special'];

    /**
     * @param  array<string, mixed>  $decoded
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array{higher_education_regimes: list<array<string, mixed>>, higher_education_components: list<array<string, mixed>>, higher_education_component_scores: list<array<string, mixed>>, higher_education_improvements: list<array<string, mixed>>, higher_education_exam_attempts: list<array<string, mixed>>, higher_education_score_events: list<array<string, mixed>>, higher_education_corrections: list<array<string, mixed>>, higher_education_grids: list<array<string, mixed>>}
     */
    public function validate(array $decoded, array &$rowIssues): array
    {
        $classUlids = [];

        foreach (is_array($decoded['classes'] ?? null) ? $decoded['classes'] : [] as $class) {
            if (is_array($class) && is_string($class['ulid'] ?? null)) {
                $classUlids[$class['ulid']] = true;
            }
        }

        $classOfEnrollment = [];

        foreach (is_array($decoded['enrollments'] ?? null) ? $decoded['enrollments'] : [] as $enrollment) {
            if (is_array($enrollment) && is_string($enrollment['ulid'] ?? null) && is_string($enrollment['class_ulid'] ?? null)) {
                $classOfEnrollment[$enrollment['ulid']] = $enrollment['class_ulid'];
            }
        }

        $regimes = $this->regimes($decoded, $classUlids, $rowIssues);
        $components = $this->components($decoded, $regimes, $rowIssues);

        // A regime whose components do not add up to 100 % is not a regime the module could have
        // saved: it leaves, whole, with its components.
        $totals = [];

        foreach ($components as $component) {
            $totals[$component['regime_ulid']] = bcadd($totals[$component['regime_ulid']] ?? '0', DecimalString::from($component['weight']), 2);
        }

        foreach ($regimes as $ulid => $regime) {
            if (isset($totals[$ulid]) && bccomp(DecimalString::from($totals[$ulid]), '100.00', 2) !== 0) {
                $rowIssues[] = ['domain' => self::REGIMES, 'ulid' => $ulid, 'reason' => (string) __('Regime de avaliação incoerente: a soma dos pesos das provas não é 100 %.')];
                unset($regimes[$ulid]);
            }
        }

        $components = array_filter($components, fn (array $component): bool => isset($regimes[$component['regime_ulid']]));
        $componentsByUlid = [];

        foreach ($components as $component) {
            $componentsByUlid[$component['ulid']] = $component;
        }

        $regimeOfClass = [];

        foreach ($regimes as $regime) {
            $regimeOfClass[$regime['class_ulid']] = $regime;
        }

        return [
            self::REGIMES => array_values($regimes),
            self::COMPONENTS => array_values($components),
            self::SCORES => $this->scores($decoded, $componentsByUlid, $regimes, $classOfEnrollment, $rowIssues),
            self::IMPROVEMENTS => $this->improvements($decoded, $regimeOfClass, $classOfEnrollment, $rowIssues),
            self::ATTEMPTS => $attempts = $this->attempts($decoded, $regimeOfClass, $classOfEnrollment, $rowIssues),
            self::GRIDS => $this->grids($decoded, $componentsByUlid, $regimes, $regimeOfClass, $classOfEnrollment, $rowIssues),
            self::EVENTS => $this->events($decoded, $regimeOfClass, $componentsByUlid, $regimes, $attempts, $classOfEnrollment, $rowIssues),
            self::CORRECTIONS => $this->corrections($decoded, $classUlids, $classOfEnrollment, $rowIssues),
        ];
    }

    /**
     * @param  array<string, mixed>  $decoded
     * @param  array<string, true>  $classUlids
     * @param  array<string, string>  $classOfEnrollment
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array<string, mixed>>
     */
    private function corrections(array $decoded, array $classUlids, array $classOfEnrollment, array &$rowIssues): array
    {
        $valid = [];
        $seen = [];
        $values = function (mixed $value): bool {
            if ($value === null) {
                return true;
            }
            if (! is_array($value)) {
                return false;
            }
            foreach ($value as $field => $text) {
                if (! in_array($field, self::CORRECTION_FIELDS, true) || ($text !== null && (! is_string($text) || mb_strlen($text) > self::MAX_TEXT))) {
                    return false;
                }
            }

            return true;
        };

        foreach ($this->rowsOf($decoded, self::CORRECTIONS) as $row) {
            $ulid = $this->ulidOf($row);
            $classUlid = $row['class_ulid'] ?? null;
            $enrollmentUlid = $row['enrollment_ulid'] ?? null;
            $reason = $row['reason'] ?? null;
            $createdAt = $this->moment($row['created_at'] ?? null);

            if ($ulid === null || isset($seen[$ulid]) || ! is_string($classUlid) || ! isset($classUlids[$classUlid])
                || ($enrollmentUlid !== null && (! is_string($enrollmentUlid) || ($classOfEnrollment[$enrollmentUlid] ?? null) !== $classUlid))
                || ! in_array($row['kind'] ?? null, self::CORRECTION_KINDS, true)
                || ! $values($row['previous'] ?? null) || ! $values($row['new'] ?? null)
                || ($reason !== null && (! is_string($reason) || mb_strlen($reason) > self::MAX_TEXT))
                || $createdAt === null) {
                $rowIssues[] = ['domain' => self::CORRECTIONS, 'ulid' => $ulid, 'reason' => (string) __('Retificação do Ensino Superior com campos em falta, inválidos ou repetida.')];

                continue;
            }

            $seen[$ulid] = true;
            $valid[] = [
                'ulid' => $ulid, 'class_ulid' => $classUlid, 'enrollment_ulid' => $enrollmentUlid, 'kind' => $row['kind'],
                'previous' => $row['previous'] ?? null, 'new' => $row['new'] ?? null, 'reason' => $reason,
                'recorded_by_email' => $this->email($row['recorded_by_email'] ?? null), 'created_at' => $createdAt,
            ];
        }

        return $valid;
    }

    /**
     * @param  array<string, mixed>  $decoded
     * @param  array<string, true>  $classUlids
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, array<string, mixed>> by ulid
     */
    private function regimes(array $decoded, array $classUlids, array &$rowIssues): array
    {
        $valid = [];
        $classesTaken = [];

        foreach ($this->rowsOf($decoded, self::REGIMES) as $row) {
            $ulid = $this->ulidOf($row);
            $regime = $this->regime($row, $classUlids);

            if ($regime === null) {
                $rowIssues[] = ['domain' => self::REGIMES, 'ulid' => $ulid, 'reason' => (string) __('Regime de avaliação do ensino superior com campos em falta, inválidos ou sem turma neste ficheiro.')];

                continue;
            }

            if (isset($valid[$regime['ulid']]) || isset($classesTaken[$regime['class_ulid']])) {
                $rowIssues[] = ['domain' => self::REGIMES, 'ulid' => $ulid, 'reason' => (string) __('Regime de avaliação duplicado neste ficheiro (um por unidade curricular).')];

                continue;
            }

            $valid[$regime['ulid']] = $regime;
            $classesTaken[$regime['class_ulid']] = true;
        }

        return $valid;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, true>  $classUlids
     * @return array<string, mixed>|null
     */
    private function regime(array $row, array $classUlids): ?array
    {
        $globalMinimum = $this->decimal($row['global_minimum'] ?? null, '0', '20');
        $improvementMax = $this->decimal($row['improvement_max'] ?? null, '0', '9.99');
        $examMinimum = $this->decimal($row['exam_minimum'] ?? null, '0', '9999.99');
        $examMaxScore = $this->decimal($row['exam_max_score'] ?? null, '0.01', '9999.99');
        $portfolioCap = ($row['portfolio_cap'] ?? null) === null ? null : $this->decimal($row['portfolio_cap'], '0', '999.99');
        $criteria = $row['criteria'] ?? null;
        $revision = array_key_exists('revision', $row) ? $row['revision'] : 1;

        if (! is_int($revision) || $revision < 1 || $revision > 4294967295) {
            return null;
        }

        if (! $this->isUlid($row['ulid'] ?? null) || ! is_string($row['class_ulid'] ?? null) || ! isset($classUlids[$row['class_ulid']])
            || $globalMinimum === null || $improvementMax === null || $examMinimum === null || $examMaxScore === null
            || (($row['portfolio_cap'] ?? null) !== null && $portfolioCap === null)
            || ! $this->criteriaAreValid($criteria)) {
            return null;
        }

        return [
            'ulid' => $row['ulid'], 'class_ulid' => $row['class_ulid'],
            'global_minimum' => $globalMinimum, 'improvement_max' => $improvementMax, 'exam_minimum' => $examMinimum,
            'exam_max_score' => $examMaxScore, 'portfolio_cap' => $portfolioCap, 'criteria' => $criteria === null ? null : array_values($criteria),
            // Schema v56 — absent in a backup ≤55: the regime was never revised (1).
            'revision' => $revision,
            'created_at' => $this->moment($row['created_at'] ?? null), 'updated_at' => $this->moment($row['updated_at'] ?? null),
        ];
    }

    private function criteriaAreValid(mixed $criteria): bool
    {
        if ($criteria === null) {
            return true;
        }

        if (! is_array($criteria) || count($criteria) > 10) {
            return false;
        }

        foreach ($criteria as $criterion) {
            if (! is_string($criterion) || $criterion === '' || mb_strlen($criterion) > 200) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $decoded
     * @param  array<string, array<string, mixed>>  $regimes
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array<string, mixed>>
     */
    private function components(array $decoded, array $regimes, array &$rowIssues): array
    {
        $valid = [];
        $positions = [];
        $perRegime = [];

        foreach ($this->rowsOf($decoded, self::COMPONENTS) as $row) {
            $ulid = $this->ulidOf($row);
            $component = $this->component($row, $regimes);

            if ($component === null) {
                $rowIssues[] = ['domain' => self::COMPONENTS, 'ulid' => $ulid, 'reason' => (string) __('Prova de um regime de avaliação com campos em falta, inválidos ou sem regime neste ficheiro.')];

                continue;
            }

            $regimeUlid = $component['regime_ulid'];

            if (isset($valid[$component['ulid']]) || isset($positions[$regimeUlid][$component['position']]) || ($perRegime[$regimeUlid] ?? 0) >= self::MAX_COMPONENTS) {
                $rowIssues[] = ['domain' => self::COMPONENTS, 'ulid' => $ulid, 'reason' => (string) __('Prova duplicada, com posição repetida ou em excesso neste ficheiro.')];

                continue;
            }

            $valid[$component['ulid']] = $component;
            $positions[$regimeUlid][$component['position']] = true;
            $perRegime[$regimeUlid] = ($perRegime[$regimeUlid] ?? 0) + 1;
        }

        return array_values($valid);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, array<string, mixed>>  $regimes
     * @return array<string, mixed>|null
     */
    private function component(array $row, array $regimes): ?array
    {
        $weight = $this->decimal($row['weight'] ?? null, '0.01', '100');
        $minimumValue = ($row['minimum_value'] ?? null) === null ? null : $this->decimal($row['minimum_value'], '0', '9999.99');
        $minimumBase = $this->decimal($row['minimum_base'] ?? null, '0.01', '9999.99');
        $maxScore = $this->decimal($row['max_score'] ?? null, '0.01', '9999.99');
        $position = $row['position'] ?? null;

        if (! $this->isUlid($row['ulid'] ?? null) || ! is_string($row['regime_ulid'] ?? null) || ! isset($regimes[$row['regime_ulid']])
            || ! is_string($row['label'] ?? null) || trim($row['label']) === '' || mb_strlen($row['label']) > 120
            || ! is_int($position) || $position < 1 || $position > 65535
            || $weight === null || $minimumBase === null || $maxScore === null
            || (($row['minimum_value'] ?? null) !== null && $minimumValue === null)
            || ! is_bool($row['allows_portfolio'] ?? null)) {
            return null;
        }

        return [
            'ulid' => $row['ulid'], 'regime_ulid' => $row['regime_ulid'], 'label' => $row['label'], 'position' => $position,
            'weight' => $weight, 'minimum_value' => $minimumValue, 'minimum_base' => $minimumBase, 'max_score' => $maxScore,
            'allows_portfolio' => $row['allows_portfolio'],
            'created_at' => $this->moment($row['created_at'] ?? null), 'updated_at' => $this->moment($row['updated_at'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $decoded
     * @param  array<string, array<string, mixed>>  $components
     * @param  array<string, array<string, mixed>>  $regimes
     * @param  array<string, string>  $classOfEnrollment
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array<string, mixed>>
     */
    private function scores(array $decoded, array $components, array $regimes, array $classOfEnrollment, array &$rowIssues): array
    {
        $valid = [];
        $seen = [];

        foreach ($this->rowsOf($decoded, self::SCORES) as $row) {
            $component = is_string($row['component_ulid'] ?? null) ? ($components[$row['component_ulid']] ?? null) : null;
            $regime = $component === null ? null : ($regimes[$component['regime_ulid']] ?? null);
            $score = $component === null || $regime === null ? null : $this->score($row, $component, $regime, $classOfEnrollment);

            if ($score === null) {
                $rowIssues[] = ['domain' => self::SCORES, 'ulid' => null, 'reason' => (string) __('Classificação de uma prova com campos em falta, inválidos ou de um aluno que não é desta unidade curricular.')];

                continue;
            }

            $key = $score['component_ulid'].':'.$score['enrollment_ulid'];

            if (isset($seen[$key])) {
                $rowIssues[] = ['domain' => self::SCORES, 'ulid' => null, 'reason' => (string) __('Classificação de uma prova duplicada neste ficheiro.')];

                continue;
            }

            $seen[$key] = true;
            $valid[] = $score;
        }

        return $valid;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $component
     * @param  array<string, mixed>  $regime
     * @param  array<string, string>  $classOfEnrollment
     * @return array<string, mixed>|null
     */
    private function score(array $row, array $component, array $regime, array $classOfEnrollment): ?array
    {
        $status = $row['status'] ?? null;
        $enrollmentUlid = $row['enrollment_ulid'] ?? null;
        $score = ($row['score'] ?? null) === null ? null : $this->decimal($row['score'], '0', (string) $component['max_score']);
        $points = ($row['portfolio_points'] ?? null) === null ? null : $this->decimal($row['portfolio_points'], '0', (string) ($regime['portfolio_cap'] ?? '0'));

        if (! is_string($status) || ! in_array($status, self::SCORE_STATUSES, true)
            || ! is_string($enrollmentUlid) || ($classOfEnrollment[$enrollmentUlid] ?? null) !== $regime['class_ulid']
            || (($row['score'] ?? null) !== null && $score === null)
            || (($row['portfolio_points'] ?? null) !== null && $points === null)
            // A absence never carries a score; «registada» without a value is not stored (empty is not zero).
            || ($status === 'absent' && $score !== null)
            || ($status === 'recorded' && $score === null)) {
            return null;
        }

        // Portfolio points: only in a component that admits them, never above the score.
        if ($points !== null && (! $component['allows_portfolio'] || $regime['portfolio_cap'] === null || ($score !== null && bccomp(DecimalString::from($points), DecimalString::from($score), 2) > 0))) {
            return null;
        }

        return [
            'component_ulid' => $component['ulid'], 'enrollment_ulid' => $enrollmentUlid, 'score' => $score, 'status' => $status,
            'portfolio_points' => $points, 'recorded_by_email' => $this->email($row['recorded_by_email'] ?? null),
            ...$this->fraction($row),
            'created_at' => $this->moment($row['created_at'] ?? null), 'updated_at' => $this->moment($row['updated_at'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $decoded
     * @param  array<string, array<string, mixed>>  $regimeOfClass
     * @param  array<string, string>  $classOfEnrollment
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array<string, mixed>>
     */
    private function improvements(array $decoded, array $regimeOfClass, array $classOfEnrollment, array &$rowIssues): array
    {
        $valid = [];
        $seen = [];

        foreach ($this->rowsOf($decoded, self::IMPROVEMENTS) as $row) {
            $classUlid = $row['class_ulid'] ?? null;
            $enrollmentUlid = $row['enrollment_ulid'] ?? null;
            $regime = is_string($classUlid) ? ($regimeOfClass[$classUlid] ?? null) : null;
            $value = $regime === null ? null : $this->decimal($row['value'] ?? null, '0', (string) $regime['improvement_max']);
            $justification = $row['justification'] ?? null;

            if ($regime === null || $value === null || ! is_string($enrollmentUlid) || ($classOfEnrollment[$enrollmentUlid] ?? null) !== $classUlid
                || ! is_string($justification) || trim($justification) === '' || mb_strlen($justification) > self::MAX_TEXT
                || isset($seen[$enrollmentUlid])) {
                $rowIssues[] = ['domain' => self::IMPROVEMENTS, 'ulid' => null, 'reason' => (string) __('Melhoria de nota com campos em falta, inválidos, sem justificação, repetida ou de um aluno que não é desta unidade curricular.')];

                continue;
            }

            $seen[$enrollmentUlid] = true;
            $valid[] = [
                'class_ulid' => $classUlid, 'enrollment_ulid' => $enrollmentUlid, 'value' => $value, 'justification' => $justification,
                'recorded_by_email' => $this->email($row['recorded_by_email'] ?? null),
                'created_at' => $this->moment($row['created_at'] ?? null), 'updated_at' => $this->moment($row['updated_at'] ?? null),
            ];
        }

        return $valid;
    }

    /**
     * @param  array<string, mixed>  $decoded
     * @param  array<string, array<string, mixed>>  $regimeOfClass
     * @param  array<string, string>  $classOfEnrollment
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array<string, mixed>>
     */
    private function attempts(array $decoded, array $regimeOfClass, array $classOfEnrollment, array &$rowIssues): array
    {
        $valid = [];
        $seen = [];

        foreach ($this->rowsOf($decoded, self::ATTEMPTS) as $row) {
            $ulid = $this->ulidOf($row);
            $classUlid = $row['class_ulid'] ?? null;
            $enrollmentUlid = $row['enrollment_ulid'] ?? null;
            $regime = is_string($classUlid) ? ($regimeOfClass[$classUlid] ?? null) : null;
            $score = ($row['score'] ?? null) === null || $regime === null ? null : $this->decimal($row['score'], '0', (string) $regime['exam_max_score']);
            $status = $row['status'] ?? null;
            $takenOn = $row['taken_on'] ?? null;

            if ($regime === null || $ulid === null || isset($seen[$ulid])
                || ! is_string($enrollmentUlid) || ($classOfEnrollment[$enrollmentUlid] ?? null) !== $classUlid
                || ! is_string($row['season'] ?? null) || ! in_array($row['season'], self::SEASONS, true)
                || ! is_string($status) || ! in_array($status, self::ATTEMPT_STATUSES, true)
                || (($row['score'] ?? null) !== null && $score === null)
                || ($status === 'absent' && $score !== null)
                || ($takenOn !== null && (! is_string($takenOn) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $takenOn) !== 1 || strtotime($takenOn) === false))) {
                $rowIssues[] = ['domain' => self::ATTEMPTS, 'ulid' => $ulid, 'reason' => (string) __('Tentativa de exame com campos em falta, inválidos, repetida ou de um aluno que não é desta unidade curricular.')];

                continue;
            }

            $seen[$ulid] = true;
            $valid[] = [
                'ulid' => $ulid, 'class_ulid' => $classUlid, 'enrollment_ulid' => $enrollmentUlid, 'season' => $row['season'],
                'taken_on' => $takenOn, 'score' => $score, 'status' => $status,
                ...$this->fraction($row),
                'recorded_by_email' => $this->email($row['recorded_by_email'] ?? null),
                'created_at' => $this->moment($row['created_at'] ?? null), 'updated_at' => $this->moment($row['updated_at'] ?? null),
            ];
        }

        return $valid;
    }

    /**
     * Schema v56 — the score history: append-only evidence of what was registered. A row is valid
     * when it points at a unit with a regime, an enrolment of that unit and — by subject — a test of
     * that regime or an exam attempt of that enrolment, carries a known action of its subject, and
     * every decimal has at most two places and fits its column. Never repeated within the file.
     *
     * @param  array<string, mixed>  $decoded
     * @param  array<string, array<string, mixed>>  $regimeOfClass
     * @param  array<string, array<string, mixed>>  $components
     * @param  array<string, array<string, mixed>>  $regimes
     * @param  list<array<string, mixed>>  $attempts
     * @param  array<string, string>  $classOfEnrollment
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array<string, mixed>>
     */
    private function events(array $decoded, array $regimeOfClass, array $components, array $regimes, array $attempts, array $classOfEnrollment, array &$rowIssues): array
    {
        $classOfComponent = [];

        foreach ($components as $component) {
            $classOfComponent[$component['ulid']] = $regimes[$component['regime_ulid']]['class_ulid'] ?? null;
        }

        $attemptByUlid = [];

        foreach ($attempts as $attempt) {
            $attemptByUlid[$attempt['ulid']] = $attempt;
        }

        $statuses = array_values(array_unique([...self::SCORE_STATUSES, ...self::ATTEMPT_STATUSES]));
        $valid = [];
        $seen = [];

        foreach ($this->rowsOf($decoded, self::EVENTS) as $row) {
            $ulid = $this->ulidOf($row);
            $classUlid = $row['class_ulid'] ?? null;
            $enrollmentUlid = $row['enrollment_ulid'] ?? null;
            $subject = $row['subject'] ?? null;
            $action = $row['action'] ?? null;
            $componentUlid = $row['component_ulid'] ?? null;
            $attemptUlid = $row['exam_attempt_ulid'] ?? null;

            $decimals = [];
            $decimalsOk = true;

            foreach (['previous_value' => '9999.99', 'new_value' => '9999.99', 'max_score' => '9999.99', 'previous_portfolio_points' => '999.99', 'new_portfolio_points' => '999.99'] as $field => $maximum) {
                $decimals[$field] = ($row[$field] ?? null) === null ? null : $this->decimal($row[$field], '0', $maximum);
                $decimalsOk = $decimalsOk && (($row[$field] ?? null) === null || $decimals[$field] !== null);
            }

            $statusOk = true;

            foreach (['previous_status', 'new_status'] as $field) {
                $statusOk = $statusOk && (($row[$field] ?? null) === null || (is_string($row[$field]) && in_array($row[$field], $statuses, true)));
            }

            $textOk = true;

            foreach (['justification', 'reason'] as $field) {
                $textOk = $textOk && (($row[$field] ?? null) === null || (is_string($row[$field]) && mb_strlen($row[$field]) <= self::MAX_TEXT));
            }

            $parentOk = match ($subject) {
                'score' => is_string($componentUlid) && ($classOfComponent[$componentUlid] ?? null) === $classUlid && $attemptUlid === null,
                'exam', 'exam_decision' => is_string($attemptUlid) && ($attemptByUlid[$attemptUlid]['enrollment_ulid'] ?? null) === $enrollmentUlid && $componentUlid === null,
                'improvement' => $componentUlid === null && $attemptUlid === null,
                default => false,
            };

            if ($ulid === null) {
                $rowIssues[] = ['domain' => self::EVENTS, 'ulid' => null, 'reason' => (string) __('A linha do histórico não tem identificador válido.')];

                continue;
            }

            // Cada recusa diz QUAL é a linha (o ulid) e PORQUÊ, sem repetir valores de estudantes: o histórico nunca se perde em silêncio.
            $cause = match (true) {
                isset($seen[$ulid]) => 'A linha do histórico não tem identificador ou está repetida neste ficheiro.',
                ! is_string($classUlid) || ! isset($regimeOfClass[$classUlid]) => 'A unidade desta linha do histórico não tem regime de avaliação neste ficheiro.',
                ! is_string($enrollmentUlid) || ($classOfEnrollment[$enrollmentUlid] ?? null) !== $classUlid => 'O estudante desta linha do histórico não está inscrito na unidade a que ela pertence.',
                ! is_string($subject) || ! isset(self::EVENT_ACTIONS[$subject]) => 'O assunto desta linha do histórico («'.(is_string($subject) ? $subject : '?').'») não existe.',
                ! is_string($action) || ! in_array($action, self::EVENT_ACTIONS[$subject], true) => 'A ação «'.(is_string($action) ? $action : '?').'» não existe para o assunto «'.$subject.'».',
                ! $parentOk => 'A prova ou a tentativa de exame a que esta linha do histórico se refere não existe neste ficheiro, ou não é desta unidade.',
                ! $decimalsOk => 'Um valor desta linha do histórico não é um decimal exato com duas casas dentro dos limites.',
                ! $statusOk => 'Um estado desta linha do histórico não existe.',
                ! $textOk => 'Um texto desta linha do histórico excede o limite de '.self::MAX_TEXT.' caracteres.',
                ($row['operation_ulid'] ?? null) !== null && ! $this->isUlid($row['operation_ulid']) => 'O identificador da operação desta linha do histórico é inválido.',
                $this->moment($row['created_at'] ?? null) === null => 'A data desta linha do histórico é inválida.',
                default => null,
            };

            if ($cause !== null) {
                $rowIssues[] = ['domain' => self::EVENTS, 'ulid' => $ulid, 'reason' => (string) __($cause)];

                continue;
            }

            $seen[$ulid] = true;
            $valid[] = [
                'ulid' => $ulid, 'class_ulid' => $classUlid, 'enrollment_ulid' => $enrollmentUlid, 'subject' => $subject, 'action' => $action,
                'component_ulid' => $componentUlid, 'exam_attempt_ulid' => $attemptUlid,
                'previous_status' => $row['previous_status'] ?? null, 'new_status' => $row['new_status'] ?? null,
                ...$decimals,
                'justification' => $row['justification'] ?? null, 'reason' => $row['reason'] ?? null,
                'operation_ulid' => $row['operation_ulid'] ?? null,
                'recorded_by_email' => $this->email($row['recorded_by_email'] ?? null),
                'created_at' => $this->moment($row['created_at'] ?? null),
            ];
        }

        return $valid;
    }

    /**
     * @param  array<string, mixed>  $decoded
     * @return list<array<string, mixed>>
     */
    private function rowsOf(array $decoded, string $key): array
    {
        $rows = [];

        foreach (is_array($decoded[$key] ?? null) ? $decoded[$key] : [] as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /** @param  array<string, mixed>  $row */
    private function ulidOf(array $row): ?string
    {
        return $this->isUlid($row['ulid'] ?? null) ? (string) $row['ulid'] : null;
    }

    private function isUlid(mixed $value): bool
    {
        return is_string($value) && Str::isUlid($value);
    }

    /**
     * An exact decimal, as the text the export writes («9.50»): never a float, which would have
     * lost the digits on the way. Whole numbers are accepted as such. Returned with two decimals
     * and inside [$minimum, $maximum], or null.
     *
     * @return numeric-string|null
     */
    private function decimal(mixed $value, string $minimum, string $maximum, int $digits = 4): ?string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }

        if (! is_string($value) || preg_match('/^\d{1,'.$digits.'}(\.\d{1,2})?$/', $value) !== 1) {
            return null;
        }

        $normalised = bcadd(DecimalString::from($value), '0', 2);

        if (bccomp($normalised, DecimalString::from($minimum), 2) < 0 || bccomp($normalised, DecimalString::from($maximum), 2) > 0) {
            return null;
        }

        return $normalised;
    }

    private function email(mixed $value): ?string
    {
        return is_string($value) && $value !== '' && mb_strlen($value) <= 255 ? $value : null;
    }

    private function moment(mixed $value): ?string
    {
        return is_string($value) && $value !== '' && strtotime($value) !== false ? $value : null;
    }

    /**
     * Schema v59 — a fração exata de uma classificação de grelha; uma fração incoerente ignora-se
     * (fica a classificação, sem a fração).
     *
     * @param  array<string, mixed>  $row
     * @return array{raw_points: string|null, raw_max: string|null}
     */
    private function fraction(array $row): array
    {
        $points = $this->decimal($row['raw_points'] ?? null, '0', '999999.99', 6);
        $max = $this->decimal($row['raw_max'] ?? null, '0.01', '999999.99', 6);

        if ($points === null || $max === null || bccomp(DecimalString::from($points), DecimalString::from($max), 2) > 0) {
            return ['raw_points' => null, 'raw_max' => null];
        }

        return ['raw_points' => $points, 'raw_max' => $max];
    }

    /**
     * Schema v59 — uma grelha entra inteira ou fica de fora: a prova ou a época, as questões, as
     * células dentro da cotação e os estados de estudantes desta unidade.
     *
     * @param  array<string, mixed>  $decoded
     * @param  array<string, array<string, mixed>>  $components
     * @param  array<string, array<string, mixed>>  $regimes
     * @param  array<string, array<string, mixed>>  $regimeOfClass
     * @param  array<string, string>  $classOfEnrollment
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array<string, mixed>>
     */
    private function grids(array $decoded, array $components, array $regimes, array $regimeOfClass, array $classOfEnrollment, array &$rowIssues): array
    {
        $valid = [];
        $taken = [];

        foreach ($this->rowsOf($decoded, self::GRIDS) as $row) {
            $ulid = $this->ulidOf($row);
            $grid = $this->grid($row, $components, $regimes, $regimeOfClass, $classOfEnrollment);
            $target = $grid === null ? '' : ($grid['component_ulid'] ?? "{$grid['class_ulid']}:{$grid['season']}");

            if ($grid === null || isset($valid[$grid['ulid']]) || isset($taken[$target])) {
                $rowIssues[] = ['domain' => self::GRIDS, 'ulid' => $ulid, 'reason' => (string) __('Grelha de correção com campos em falta, inválidos, repetida ou sem a prova neste ficheiro.')];

                continue;
            }

            $taken[$target] = true;
            $valid[$grid['ulid']] = $grid;
        }

        return array_values($valid);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, array<string, mixed>>  $components
     * @param  array<string, array<string, mixed>>  $regimes
     * @param  array<string, array<string, mixed>>  $regimeOfClass
     * @param  array<string, string>  $classOfEnrollment
     * @return array<string, mixed>|null
     */
    private function grid(array $row, array $components, array $regimes, array $regimeOfClass, array $classOfEnrollment): ?array
    {
        $classUlid = $row['class_ulid'] ?? null;
        $componentUlid = $row['component_ulid'] ?? null;
        $season = $row['season'] ?? null;
        $revision = $row['revision'] ?? null;

        if (! $this->isUlid($row['ulid'] ?? null) || ! is_string($classUlid) || ! isset($regimeOfClass[$classUlid])
            || ! is_int($revision) || $revision < 1 || ($componentUlid === null) === ($season === null)
            || ($season !== null && ! in_array($season, self::SEASONS, true))
            || ! is_array($row['items'] ?? null) || ! is_array($row['cells'] ?? null) || ! is_array($row['students'] ?? null)
            || count($row['items']) > 100) {
            return null;
        }

        if ($componentUlid !== null) {
            $component = is_string($componentUlid) ? ($components[$componentUlid] ?? null) : null;
            if ($component === null || ($regimes[$component['regime_ulid']]['class_ulid'] ?? null) !== $classUlid) {
                return null;
            }
        }

        $items = [];
        foreach ($row['items'] as $item) {
            $max = is_array($item) ? $this->decimal($item['max_points'] ?? null, '0.01', '9999.99') : null;
            $group = is_array($item) ? ($item['group_label'] ?? null) : null;
            if ($max === null || ! $this->isUlid($item['ulid'] ?? null) || isset($items[$item['ulid']])
                || ! is_string($item['label'] ?? null) || trim($item['label']) === '' || mb_strlen($item['label']) > 60
                || ($group !== null && (! is_string($group) || mb_strlen($group) > 60))
                || ! is_int($item['position'] ?? null) || $item['position'] < 1 || $item['position'] > 65535) {
                return null;
            }
            // v60; ausente numa cópia 59.
            $note = $item['criterion_note'] ?? null;
            if ($note !== null && (! is_string($note) || mb_strlen($note) > InstrumentItem::NOTE_MAX_LENGTH)) {
                return null;
            }
            $items[$item['ulid']] = ['ulid' => $item['ulid'], 'position' => $item['position'], 'group_label' => $group, 'label' => $item['label'], 'max_points' => $max, 'criterion_note' => $note];
        }

        $cells = [];
        foreach ($row['cells'] as $cell) {
            $itemUlid = is_array($cell) ? ($cell['item_ulid'] ?? null) : null;
            $enrollment = is_array($cell) ? ($cell['enrollment_ulid'] ?? null) : null;
            if (! is_string($itemUlid) || ! isset($items[$itemUlid]) || ! is_string($enrollment) || ($classOfEnrollment[$enrollment] ?? null) !== $classUlid
                || ! in_array($cell['state'] ?? null, HigherEducationGridCell::STATES, true) || ! is_int($cell['version'] ?? null) || $cell['version'] < 1
                || isset($cells["{$enrollment}:{$itemUlid}"])) {
                return null;
            }
            $points = ($cell['points'] ?? null) === null ? null : $this->decimal($cell['points'], '0', (string) $items[$itemUlid]['max_points']);
            if (($cell['state'] === HigherEducationGridCell::STATE_SCORED) !== ($points !== null)) {
                return null;
            }
            $cells["{$enrollment}:{$itemUlid}"] = [
                'item_ulid' => $itemUlid, 'enrollment_ulid' => $enrollment, 'state' => $cell['state'], 'points' => $points,
                'version' => $cell['version'], 'updated_by_email' => $this->email($cell['updated_by_email'] ?? null),
            ];
        }

        $students = [];
        foreach ($row['students'] as $student) {
            $enrollment = is_array($student) ? ($student['enrollment_ulid'] ?? null) : null;
            if (! is_string($enrollment) || ($classOfEnrollment[$enrollment] ?? null) !== $classUlid || isset($students[$enrollment])
                || ! in_array($student['status'] ?? null, HigherEducationGridStudent::STATUSES, true)
                || ! is_int($student['version'] ?? null) || $student['version'] < 0) {
                return null;
            }
            $comment = $student['comment'] ?? null;
            $commentVersion = $student['comment_version'] ?? 0;
            if (($comment !== null && (! is_string($comment) || InstrumentStudentComment::bodyLimitViolation($comment) !== null))
                || ! is_int($commentVersion) || $commentVersion < 0) {
                return null;
            }
            $students[$enrollment] = [
                'enrollment_ulid' => $enrollment, 'status' => $student['status'], 'version' => $student['version'],
                'comment' => $comment, 'comment_version' => $commentVersion,
                'transferred_event_ulid' => $this->isUlid($student['transferred_event_ulid'] ?? null) ? $student['transferred_event_ulid'] : null,
                'transferred_attempt_ulid' => $this->isUlid($student['transferred_attempt_ulid'] ?? null) ? $student['transferred_attempt_ulid'] : null,
                'updated_by_email' => $this->email($student['updated_by_email'] ?? null),
            ];
        }

        $appliedOn = $row['applied_on'] ?? null;

        return [
            'ulid' => $row['ulid'], 'class_ulid' => $classUlid, 'component_ulid' => $componentUlid, 'season' => $season,
            'applied_on' => is_string($appliedOn) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $appliedOn) === 1 ? $appliedOn : null,
            'revision' => $revision, 'confirmed_at' => $this->moment($row['confirmed_at'] ?? null),
            'confirmed_by_email' => $this->email($row['confirmed_by_email'] ?? null),
            'created_at' => $this->moment($row['created_at'] ?? null), 'updated_at' => $this->moment($row['updated_at'] ?? null),
            'items' => array_values($items), 'cells' => array_values($cells), 'students' => array_values($students),
        ];
    }
}
