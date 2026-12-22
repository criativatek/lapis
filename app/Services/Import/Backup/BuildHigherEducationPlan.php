<?php

namespace App\Services\Import\Backup;

use App\Domain\HigherEducation\DecimalString;
use App\Models\HigherEducationComponent;
use App\Models\HigherEducationComponentScore;
use App\Models\HigherEducationExamAttempt;
use App\Models\HigherEducationImprovement;
use App\Models\HigherEducationRegime;
use App\Models\Organization;
use App\Models\User;
use App\Services\Import\Backup\Concerns\ResolvesBackupReferences;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * Schema v55 (Ensino Superior) — the plan tier for the five collections of the
 * higher education module, in dependency order: the regime of a unit (a class), its components,
 * the scores of the components, the improvements and the exam attempts of an enrolment.
 *
 * The restore does NOT ask for the `higher_education` capability, like the restore of an
 * accompaniment does not ask for its own: revoking the capability closes the area, the data stay
 * and so must the backup of them. What the restore never does is give the area back.
 *
 * NEVER OVERWRITES and NEVER DUPLICATES. A row that exists, by its ulid or by what it is about
 * (a unit's regime, a regime's component at a position, a component's score for an enrolment, an
 * enrolment's improvement), is `existing` when it is the same and a `conflict` when it differs —
 * the destination's data stay. An exam attempt is only ever added: the same ulid is the same
 * attempt. A row whose parent (class, enrolment, regime, component) is not restorable here is
 * `invalid`; one whose parent is a `conflict` is a `conflict` as well, with its reason, because
 * grades must never end up under a regime they were not given under.
 *
 * THE PREVIEW NEVER SEES THE JUSTIFICATION of an improvement: its plan rows carry no text; the
 * writer reads it from the canonical snapshot by enrolment.
 */
class BuildHigherEducationPlan
{
    use ResolvesBackupReferences;

    /**
     * @param  array<string, mixed>  $canonical  the validated snapshot (`ValidateHigherEducationRows`)
     * @param  Collection<int|string, array<string, mixed>>  $classesByUlid
     * @param  Collection<int|string, array<string, mixed>>  $enrollmentsByUlid
     * @return array{rows: array<string, list<array<string, mixed>>>}
     */
    public function build(array $canonical, Organization $destination, User $actor, Collection $classesByUlid, Collection $enrollmentsByUlid): array
    {
        $regimes = $this->regimes($canonical['higher_education_regimes'] ?? [], $destination, $classesByUlid);
        $regimesByUlid = collect($regimes)->keyBy('ulid');
        $components = $this->components($canonical['higher_education_components'] ?? [], $destination, $regimesByUlid);
        $componentsByUlid = collect($components)->keyBy('ulid');

        return ['rows' => [
            'higher_education_regimes' => $regimes,
            'higher_education_components' => $components,
            'higher_education_component_scores' => $this->scores($canonical['higher_education_component_scores'] ?? [], $destination, $actor, $componentsByUlid, $enrollmentsByUlid),
            'higher_education_improvements' => $this->improvements($canonical['higher_education_improvements'] ?? [], $destination, $actor, $classesByUlid, $enrollmentsByUlid),
            'higher_education_exam_attempts' => $this->attempts($canonical['higher_education_exam_attempts'] ?? [], $destination, $actor, $classesByUlid, $enrollmentsByUlid),
        ]];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rowsIn
     * @param  Collection<int|string, array<string, mixed>>  $classesByUlid
     * @return list<array<string, mixed>>
     */
    private function regimes(array $rowsIn, Organization $destination, Collection $classesByUlid): array
    {
        if ($rowsIn === []) {
            return [];
        }

        $lookups = $this->ulidLookups(HigherEducationRegime::class, collect($rowsIn)->pluck('ulid'), $destination);
        $classIds = $classesByUlid->pluck('existing_id')->filter();
        $byClass = $classIds->isEmpty()
            ? collect()
            : HigherEducationRegime::query()->where('organization_id', $destination->getKey())->whereIn('class_id', $classIds)->get()->keyBy('class_id');

        return array_values(collect($rowsIn)->map(function (array $row) use ($classesByUlid, $lookups, $byClass): array {
            $class = $classesByUlid->get($row['class_ulid']);

            if ($this->isDeleted($class)) {
                return $this->inheritedDeletedRow($row['ulid']);
            }

            if ($class === null || ! in_array($class['classification'], ['new', 'existing'], true)) {
                return ['ulid' => $row['ulid'], 'classification' => 'invalid', 'reason' => $this->t('A turma deste regime de avaliação não pode ser restaurada.')];
            }

            $classId = isset($class['existing_id']) ? (int) $class['existing_id'] : null;
            $match = $lookups['existing']->get($row['ulid']) ?? ($classId === null ? null : $byClass->get($classId));

            if ($match === null) {
                return [
                    ...$row, 'classification' => 'new', 'reason' => null,
                    'preserve_ulid' => ! $lookups['elsewhere']->has($row['ulid']),
                ];
            }

            if ((int) $match->class_id !== $classId) {
                return ['ulid' => $row['ulid'], 'classification' => 'conflict', 'reason' => $this->t('Já existe um regime com esta identidade, associado a outra unidade curricular.'), 'existing_id' => $match->getKey()];
            }

            $diverges = ! $this->same($match->global_minimum, $row['global_minimum']) || ! $this->same($match->improvement_max, $row['improvement_max'])
                || ! $this->same($match->exam_minimum, $row['exam_minimum']) || ! $this->same($match->exam_max_score, $row['exam_max_score'])
                || ! $this->same($match->portfolio_cap, $row['portfolio_cap']) || ($match->criteria ?? []) !== ($row['criteria'] ?? []);

            return ['ulid' => $row['ulid'], 'classification' => $diverges ? 'conflict' : 'existing', 'reason' => $diverges ? $this->conflictReason() : null, 'existing_id' => $match->getKey()];
        })->all());
    }

    /**
     * @param  array<int, array<string, mixed>>  $rowsIn
     * @param  Collection<int|string, array<string, mixed>>  $regimesByUlid
     * @return list<array<string, mixed>>
     */
    private function components(array $rowsIn, Organization $destination, Collection $regimesByUlid): array
    {
        if ($rowsIn === []) {
            return [];
        }

        $lookups = $this->ulidLookups(HigherEducationComponent::class, collect($rowsIn)->pluck('ulid'), $destination);
        $regimeIds = $regimesByUlid->pluck('existing_id')->filter();
        $byPosition = $regimeIds->isEmpty()
            ? collect()
            : HigherEducationComponent::query()->where('organization_id', $destination->getKey())->whereIn('regime_id', $regimeIds)->get()
                ->keyBy(fn (HigherEducationComponent $component): string => "{$component->regime_id}:{$component->position}");

        return array_values(collect($rowsIn)->map(function (array $row) use ($regimesByUlid, $lookups, $byPosition): array {
            $regime = $regimesByUlid->get($row['regime_ulid']);

            if ($this->isDeleted($regime)) {
                return $this->inheritedDeletedRow($row['ulid']);
            }

            if ($regime === null || ! in_array($regime['classification'], ['new', 'existing', 'conflict'], true)) {
                return ['ulid' => $row['ulid'], 'classification' => 'invalid', 'reason' => $this->t('O regime desta prova não pode ser restaurado.')];
            }

            if ($regime['classification'] === 'conflict') {
                return ['ulid' => $row['ulid'], 'classification' => 'conflict', 'reason' => $this->parentConflictReason()];
            }

            $regimeId = isset($regime['existing_id']) ? (int) $regime['existing_id'] : null;
            $match = $lookups['existing']->get($row['ulid']) ?? ($regimeId === null ? null : $byPosition->get("{$regimeId}:{$row['position']}"));

            if ($match === null) {
                return [
                    ...$row, 'classification' => 'new', 'reason' => null,
                    'preserve_ulid' => ! $lookups['elsewhere']->has($row['ulid']),
                ];
            }

            if ((int) $match->regime_id !== $regimeId) {
                return ['ulid' => $row['ulid'], 'classification' => 'conflict', 'reason' => $this->t('Já existe uma prova com esta identidade, associada a outro regime.'), 'existing_id' => $match->getKey()];
            }

            $diverges = $match->label !== $row['label'] || (int) $match->position !== (int) $row['position']
                || ! $this->same($match->weight, $row['weight']) || ! $this->same($match->minimum_value, $row['minimum_value'])
                || ! $this->same($match->minimum_base, $row['minimum_base']) || ! $this->same($match->max_score, $row['max_score'])
                || $match->allows_portfolio !== $row['allows_portfolio'];

            return ['ulid' => $row['ulid'], 'classification' => $diverges ? 'conflict' : 'existing', 'reason' => $diverges ? $this->conflictReason() : null, 'existing_id' => $match->getKey()];
        })->all());
    }

    /**
     * @param  array<int, array<string, mixed>>  $rowsIn
     * @param  Collection<int|string, array<string, mixed>>  $componentsByUlid
     * @param  Collection<int|string, array<string, mixed>>  $enrollmentsByUlid
     * @return list<array<string, mixed>>
     */
    private function scores(array $rowsIn, Organization $destination, User $actor, Collection $componentsByUlid, Collection $enrollmentsByUlid): array
    {
        if ($rowsIn === []) {
            return [];
        }

        $componentIds = $componentsByUlid->pluck('existing_id')->filter();
        $existing = $componentIds->isEmpty()
            ? collect()
            : HigherEducationComponentScore::query()->where('organization_id', $destination->getKey())->whereIn('component_id', $componentIds)->get()
                ->keyBy(fn (HigherEducationComponentScore $score): string => "{$score->component_id}:{$score->enrollment_id}");

        return array_values(collect($rowsIn)->map(function (array $row) use ($componentsByUlid, $enrollmentsByUlid, $existing, $actor): array {
            $component = $componentsByUlid->get($row['component_ulid']);
            $enrollment = $enrollmentsByUlid->get($row['enrollment_ulid']);

            if ($this->isDeleted($component) || $this->isDeleted($enrollment)) {
                return $this->inheritedDeletedRow();
            }

            if ($component === null || $enrollment === null
                || ! in_array($component['classification'], ['new', 'existing', 'conflict'], true) || ! in_array($enrollment['classification'], ['new', 'existing'], true)) {
                return ['classification' => 'invalid', 'reason' => $this->t('A prova ou o aluno desta classificação não pode ser restaurado.')];
            }

            if ($component['classification'] === 'conflict') {
                return ['classification' => 'conflict', 'reason' => $this->parentConflictReason()];
            }

            $match = isset($component['existing_id'], $enrollment['existing_id'])
                ? $existing->get("{$component['existing_id']}:{$enrollment['existing_id']}")
                : null;

            if ($match !== null) {
                $diverges = ! $this->same($match->score, $row['score']) || $match->status !== $row['status'] || ! $this->same($match->portfolio_points, $row['portfolio_points']);

                return ['classification' => $diverges ? 'conflict' : 'existing', 'reason' => $diverges ? $this->conflictReason() : null, 'existing_id' => $match->getKey(), 'component_ulid' => $row['component_ulid'], 'enrollment_ulid' => $row['enrollment_ulid']];
            }

            return [
                ...Arr::except($row, ['recorded_by_email']), 'classification' => 'new', 'reason' => null,
                'recorded_by' => $this->resolveAuthor($row['recorded_by_email'] ?? null, $actor),
            ];
        })->all());
    }

    /**
     * @param  array<int, array<string, mixed>>  $rowsIn
     * @param  Collection<int|string, array<string, mixed>>  $classesByUlid
     * @param  Collection<int|string, array<string, mixed>>  $enrollmentsByUlid
     * @return list<array<string, mixed>>
     */
    private function improvements(array $rowsIn, Organization $destination, User $actor, Collection $classesByUlid, Collection $enrollmentsByUlid): array
    {
        if ($rowsIn === []) {
            return [];
        }

        $enrollmentIds = $enrollmentsByUlid->pluck('existing_id')->filter();
        $existing = $enrollmentIds->isEmpty()
            ? collect()
            : HigherEducationImprovement::query()->where('organization_id', $destination->getKey())->whereIn('enrollment_id', $enrollmentIds)->get()->keyBy('enrollment_id');

        return array_values(collect($rowsIn)->map(function (array $row) use ($classesByUlid, $enrollmentsByUlid, $existing, $actor): array {
            $class = $classesByUlid->get($row['class_ulid']);
            $enrollment = $enrollmentsByUlid->get($row['enrollment_ulid']);

            if ($this->isDeleted($class) || $this->isDeleted($enrollment)) {
                return $this->inheritedDeletedRow();
            }

            if ($class === null || $enrollment === null
                || ! in_array($class['classification'], ['new', 'existing'], true) || ! in_array($enrollment['classification'], ['new', 'existing'], true)) {
                return ['classification' => 'invalid', 'reason' => $this->t('A unidade curricular ou o aluno desta melhoria de nota não pode ser restaurado.')];
            }

            $match = isset($enrollment['existing_id']) ? $existing->get((int) $enrollment['existing_id']) : null;

            if ($match !== null) {
                $diverges = ! $this->same($match->value, $row['value']) || $match->justification !== $row['justification'];

                return ['classification' => $diverges ? 'conflict' : 'existing', 'reason' => $diverges ? $this->conflictReason() : null, 'existing_id' => $match->getKey(), 'enrollment_ulid' => $row['enrollment_ulid']];
            }

            // No justification: the preview never sees it, the writer reads it by enrolment.
            return [
                ...Arr::except($row, ['recorded_by_email', 'justification']), 'classification' => 'new', 'reason' => null,
                'recorded_by' => $this->resolveAuthor($row['recorded_by_email'] ?? null, $actor),
            ];
        })->all());
    }

    /**
     * @param  array<int, array<string, mixed>>  $rowsIn
     * @param  Collection<int|string, array<string, mixed>>  $classesByUlid
     * @param  Collection<int|string, array<string, mixed>>  $enrollmentsByUlid
     * @return list<array<string, mixed>>
     */
    private function attempts(array $rowsIn, Organization $destination, User $actor, Collection $classesByUlid, Collection $enrollmentsByUlid): array
    {
        if ($rowsIn === []) {
            return [];
        }

        $lookups = $this->ulidLookups(HigherEducationExamAttempt::class, collect($rowsIn)->pluck('ulid'), $destination);

        // The same file restored twice: the first restore may have had to give its attempts fresh
        // ulids (the file's belonged to another organization), so an attempt the account does not
        // know by ulid is still the same when an attempt of the same enrolment, season, date, state
        // and score is there and was not already matched. One for one: two identical attempts in the
        // file need two in the account.
        $enrollmentIds = $enrollmentsByUlid->pluck('existing_id')->filter();
        /** @var array<string, list<HigherEducationExamAttempt>> $pool */
        $pool = [];

        if ($enrollmentIds->isNotEmpty()) {
            $matchedByUlid = $lookups['existing']->pluck('id')->all();

            foreach (HigherEducationExamAttempt::query()->where('organization_id', $destination->getKey())->whereIn('enrollment_id', $enrollmentIds)->orderBy('id')->get() as $candidate) {
                if (! in_array($candidate->getKey(), $matchedByUlid, true)) {
                    $pool[$this->attemptKey($candidate->enrollment_id, $candidate->season, $candidate->taken_on?->toDateString(), $candidate->status, $candidate->score)][] = $candidate;
                }
            }
        }

        return array_values(collect($rowsIn)->map(function (array $row) use ($classesByUlid, $enrollmentsByUlid, $lookups, $actor, &$pool): array {
            $class = $classesByUlid->get($row['class_ulid']);
            $enrollment = $enrollmentsByUlid->get($row['enrollment_ulid']);

            if ($this->isDeleted($class) || $this->isDeleted($enrollment)) {
                return $this->inheritedDeletedRow($row['ulid']);
            }

            if ($class === null || $enrollment === null
                || ! in_array($class['classification'], ['new', 'existing'], true) || ! in_array($enrollment['classification'], ['new', 'existing'], true)) {
                return ['ulid' => $row['ulid'], 'classification' => 'invalid', 'reason' => $this->t('A unidade curricular ou o aluno desta tentativa de exame não pode ser restaurado.')];
            }

            $match = $lookups['existing']->get($row['ulid']);

            if ($match !== null) {
                $enrollmentId = isset($enrollment['existing_id']) ? (int) $enrollment['existing_id'] : null;
                $diverges = (int) $match->enrollment_id !== $enrollmentId || $match->season !== $row['season'] || $match->status !== $row['status']
                    || $match->taken_on?->toDateString() !== $row['taken_on'] || ! $this->same($match->score, $row['score']);

                return ['ulid' => $row['ulid'], 'classification' => $diverges ? 'conflict' : 'existing', 'reason' => $diverges ? $this->conflictReason() : null, 'existing_id' => $match->getKey()];
            }

            $key = isset($enrollment['existing_id'])
                ? $this->attemptKey((int) $enrollment['existing_id'], $row['season'], $row['taken_on'], $row['status'], $row['score'])
                : null;

            if ($key !== null && ($pool[$key] ?? []) !== []) {
                $same = array_shift($pool[$key]);

                return ['ulid' => $row['ulid'], 'classification' => 'existing', 'reason' => null, 'existing_id' => $same->getKey()];
            }

            return [
                ...Arr::except($row, ['recorded_by_email']), 'classification' => 'new', 'reason' => null,
                'preserve_ulid' => ! $lookups['elsewhere']->has($row['ulid']),
                'recorded_by' => $this->resolveAuthor($row['recorded_by_email'] ?? null, $actor),
            ];
        })->all());
    }

    private function attemptKey(int $enrollmentId, string $season, ?string $takenOn, string $status, int|float|string|null $score): string
    {
        return implode('|', [$enrollmentId, $season, $takenOn ?? '', $status, $score === null ? '' : bcadd(DecimalString::from($score), '0', 2)]);
    }

    /** Equal decimals (two places), or both empty — empty is not zero. */
    private function same(int|float|string|null $stored, int|float|string|null $file): bool
    {
        if ($stored === null || $file === null) {
            return $stored === null && $file === null;
        }

        return bccomp(DecimalString::from($stored), DecimalString::from($file), 2) === 0;
    }

    private function parentConflictReason(): string
    {
        return $this->t('Pertence a um regime de avaliação que já existe nesta conta com outros dados: nada é gravado debaixo dele.');
    }
}
