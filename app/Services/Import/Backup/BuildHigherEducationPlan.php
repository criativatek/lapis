<?php

namespace App\Services\Import\Backup;

use App\Domain\HigherEducation\DecimalString;
use App\Models\HigherEducationComponent;
use App\Models\HigherEducationComponentScore;
use App\Models\HigherEducationCorrection;
use App\Models\HigherEducationExamAttempt;
use App\Models\HigherEducationGrid;
use App\Models\HigherEducationImprovement;
use App\Models\HigherEducationRegime;
use App\Models\HigherEducationScoreEvent;
use App\Models\Organization;
use App\Models\User;
use App\Services\Import\Backup\Concerns\ResolvesBackupReferences;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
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

        $attempts = $this->attempts($canonical['higher_education_exam_attempts'] ?? [], $destination, $actor, $classesByUlid, $enrollmentsByUlid,
            $this->changedAttemptUlids($canonical));
        /** @var Collection<int|string, array<string, mixed>> $attemptsByUlid */
        $attemptsByUlid = collect($attempts)->filter(fn (array $row): bool => isset($row['ulid']))->keyBy('ulid');

        return ['rows' => [
            'higher_education_regimes' => $regimes,
            'higher_education_components' => $components,
            'higher_education_component_scores' => $this->scores($canonical['higher_education_component_scores'] ?? [], $destination, $actor, $componentsByUlid, $enrollmentsByUlid),
            'higher_education_improvements' => $this->improvements($canonical['higher_education_improvements'] ?? [], $destination, $actor, $classesByUlid, $enrollmentsByUlid),
            'higher_education_exam_attempts' => $attempts,
            'higher_education_grids' => $this->grids($canonical['higher_education_grids'] ?? [], $destination, $actor, $classesByUlid, $enrollmentsByUlid, $componentsByUlid),
            'higher_education_score_events' => $this->events($canonical['higher_education_score_events'] ?? [], $destination, $actor, $classesByUlid, $enrollmentsByUlid, $componentsByUlid, $attemptsByUlid),
            'higher_education_corrections' => $this->corrections($canonical['higher_education_corrections'] ?? [], $destination, $actor, $classesByUlid, $enrollmentsByUlid),
        ]];
    }

    /**
     * Schema v59. Uma grelha entra inteira quando a prova (ou a época da unidade) ainda não tem
     * nenhuma; havendo já uma, fica a da conta e nada se junta a ela.
     *
     * @param  array<int, array<string, mixed>>  $rowsIn
     * @param  Collection<int|string, array<string, mixed>>  $classesByUlid
     * @param  Collection<int|string, array<string, mixed>>  $enrollmentsByUlid
     * @param  Collection<int|string, array<string, mixed>>  $componentsByUlid
     * @return list<array<string, mixed>>
     */
    private function grids(array $rowsIn, Organization $destination, User $actor, Collection $classesByUlid, Collection $enrollmentsByUlid, Collection $componentsByUlid): array
    {
        if ($rowsIn === []) {
            return [];
        }

        $lookups = $this->ulidLookups(HigherEducationGrid::class, collect($rowsIn)->pluck('ulid'), $destination);

        return array_values(collect($rowsIn)->map(function (array $row) use ($classesByUlid, $enrollmentsByUlid, $componentsByUlid, $lookups, $destination, $actor): array {
            $class = $classesByUlid->get($row['class_ulid']);
            $component = $row['component_ulid'] === null ? null : $componentsByUlid->get($row['component_ulid']);

            if ($this->isDeleted($class) || $this->isDeleted($component)) {
                return $this->inheritedDeletedRow($row['ulid']);
            }

            /** @var list<array{enrollment_ulid: string}> $referenced */
            $referenced = [...$row['cells'], ...$row['students']];
            $enrollments = collect(array_column($referenced, 'enrollment_ulid'))->unique();
            $usable = $class !== null && in_array($class['classification'], ['new', 'existing'], true)
                && ($row['component_ulid'] === null || ($component !== null && in_array($component['classification'], ['new', 'existing'], true)))
                && $enrollments->every(fn (string $ulid): bool => in_array($enrollmentsByUlid->get($ulid)['classification'] ?? null, ['new', 'existing'], true));

            if (! $usable) {
                return ['ulid' => $row['ulid'], 'class_ulid' => $row['class_ulid'], 'classification' => 'invalid', 'reason' => $this->t('A unidade, a prova ou um aluno desta grelha de correção não pode ser restaurado.')];
            }

            $match = $lookups['existing']->get($row['ulid']);
            if ($match === null && isset($class['existing_id'])) {
                $match = HigherEducationGrid::query()->where('organization_id', $destination->getKey())->where('class_id', $class['existing_id'])
                    ->when($row['component_ulid'] === null, fn ($query) => $query->where('season', $row['season']), fn ($query) => $query->where('component_id', $component['existing_id'] ?? 0))
                    ->first();
            }
            if ($match !== null) {
                return ['ulid' => $row['ulid'], 'class_ulid' => $row['class_ulid'], 'classification' => 'existing', 'reason' => null, 'existing_id' => $match->getKey()];
            }

            return [
                ...Arr::except($row, ['confirmed_by_email']), 'classification' => 'new', 'reason' => null,
                'preserve_ulid' => ! $lookups['elsewhere']->has($row['ulid']),
                'confirmed_by' => $this->resolveAuthor($row['confirmed_by_email'] ?? null, $actor),
                'cells' => array_map(fn (array $cell): array => [...Arr::except($cell, ['updated_by_email']), 'updated_by' => $this->resolveAuthor($cell['updated_by_email'], $actor)], $row['cells']),
                'students' => array_map(fn (array $student): array => [...Arr::except($student, ['updated_by_email']), 'updated_by' => $this->resolveAuthor($student['updated_by_email'], $actor)], $row['students']),
            ];
        })->all());
    }

    /**
     * Schema v58. Só se acrescenta: o mesmo ulid é a mesma retificação; um segundo restauro do mesmo
     * ficheiro, que teve de dar ulids novos, reconhece-a pela inscrição, tipo, momento e valores.
     * O plano não leva os valores (nomes e números): quem grava lê-os do ficheiro validado.
     *
     * @param  array<int, array<string, mixed>>  $rowsIn
     * @param  Collection<int|string, array<string, mixed>>  $classesByUlid
     * @param  Collection<int|string, array<string, mixed>>  $enrollmentsByUlid
     * @return list<array<string, mixed>>
     */
    private function corrections(array $rowsIn, Organization $destination, User $actor, Collection $classesByUlid, Collection $enrollmentsByUlid): array
    {
        if ($rowsIn === []) {
            return [];
        }

        $lookups = $this->ulidLookups(HigherEducationCorrection::class, collect($rowsIn)->pluck('ulid'), $destination);
        $classIds = $classesByUlid->pluck('existing_id')->filter();
        $key = fn (?int $enrollment, int $class, string $kind, string $moment, mixed $previous, mixed $new): string => implode('|', [
            $enrollment ?? '-', $class, $kind, $moment, json_encode($previous), json_encode($new),
        ]);
        /** @var array<string, list<int>> $pool */
        $pool = [];
        if ($classIds->isNotEmpty()) {
            $matchedByUlid = $lookups['existing']->pluck('id')->all();
            foreach (HigherEducationCorrection::query()->where('organization_id', $destination->getKey())->whereIn('class_id', $classIds)->orderBy('id')->get() as $candidate) {
                if (! in_array($candidate->getKey(), $matchedByUlid, true)) {
                    $pool[$key($candidate->enrollment_id, $candidate->class_id, $candidate->kind, $candidate->created_at->format('Y-m-d H:i:s'), $candidate->previous, $candidate->new)][] = $candidate->id;
                }
            }
        }

        return array_values(collect($rowsIn)->map(function (array $row) use ($classesByUlid, $enrollmentsByUlid, $lookups, $actor, $key, &$pool): array {
            $class = $classesByUlid->get($row['class_ulid']);
            $enrollment = $row['enrollment_ulid'] === null ? null : $enrollmentsByUlid->get($row['enrollment_ulid']);

            if ($this->isDeleted($class) || $this->isDeleted($enrollment)) {
                return $this->inheritedDeletedRow($row['ulid']);
            }

            if ($class === null || ! in_array($class['classification'], ['new', 'existing'], true)
                || ($row['enrollment_ulid'] !== null && ($enrollment === null || ! in_array($enrollment['classification'], ['new', 'existing'], true)))) {
                return ['ulid' => $row['ulid'], 'classification' => 'invalid', 'reason' => $this->t('A unidade curricular ou o aluno desta retificação não pode ser restaurado.')];
            }

            $match = $lookups['existing']->get($row['ulid']);
            if ($match !== null) {
                return ['ulid' => $row['ulid'], 'classification' => 'existing', 'reason' => null, 'existing_id' => $match->getKey()];
            }

            if (isset($class['existing_id']) && ($row['enrollment_ulid'] === null || isset($enrollment['existing_id']))) {
                $found = $key($row['enrollment_ulid'] === null ? null : (int) $enrollment['existing_id'], (int) $class['existing_id'], $row['kind'],
                    Carbon::parse($row['created_at'])->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s'), $row['previous'], $row['new']);
                if (($pool[$found] ?? []) !== []) {
                    return ['ulid' => $row['ulid'], 'classification' => 'existing', 'reason' => null, 'existing_id' => array_shift($pool[$found])];
                }
            }

            return [
                ...Arr::except($row, ['recorded_by_email', 'previous', 'new', 'reason']), 'classification' => 'new', 'reason' => null,
                'preserve_ulid' => ! $lookups['elsewhere']->has($row['ulid']),
                'recorded_by' => $this->resolveAuthor($row['recorded_by_email'] ?? null, $actor),
            ];
        })->all());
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
     * @param  array<string, true>  $changedInFile
     * @return list<array<string, mixed>>
     */
    private function attempts(array $rowsIn, Organization $destination, User $actor, Collection $classesByUlid, Collection $enrollmentsByUlid, array $changedInFile): array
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
        $candidates = $enrollmentIds->isEmpty()
            ? collect()
            : HigherEducationExamAttempt::query()->where('organization_id', $destination->getKey())->whereIn('enrollment_id', $enrollmentIds)
                ->whereNotIn('id', $lookups['existing']->pluck('id')->all())->orderBy('id')->get();
        [$same, $diverged] = $this->pairAttempts($rowsIn, $candidates, $lookups['existing'], $enrollmentsByUlid, $changedInFile);

        return array_values(collect($rowsIn)->map(function (array $row) use ($classesByUlid, $enrollmentsByUlid, $lookups, $actor, $same, $diverged): array {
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

            if (isset($same[$row['ulid']])) {
                return ['ulid' => $row['ulid'], 'classification' => 'existing', 'reason' => null, 'existing_id' => $same[$row['ulid']]];
            }

            if (isset($diverged[$row['ulid']])) {
                return ['ulid' => $row['ulid'], 'classification' => 'conflict', 'reason' => $this->conflictReason(), 'existing_id' => $diverged[$row['ulid']]];
            }

            return [
                ...Arr::except($row, ['recorded_by_email']), 'classification' => 'new', 'reason' => null,
                'preserve_ulid' => ! $lookups['elsewhere']->has($row['ulid']),
                'recorded_by' => $this->resolveAuthor($row['recorded_by_email'] ?? null, $actor),
            ];
        })->all());
    }

    /**
     * Schema v56 — the score history. APPEND-ONLY: a line is never rewritten. The same ulid in the
     * account is the same line (`existing`); a line whose ulid belongs to another organization came
     * back under a fresh ulid in an earlier restore, so it is the same when a line with the same
     * cell, action, values and moment is there and was not already matched (one for one) — restoring
     * the same file twice never duplicates. A line under a test, attempt or enrolment that is a
     * `conflict` is a `conflict` as well: history is never written under data it does not belong to.
     * The preview never sees the justification or the reason: the writer reads them from the snapshot.
     *
     * @param  array<int, array<string, mixed>>  $rowsIn
     * @param  Collection<int|string, array<string, mixed>>  $classesByUlid
     * @param  Collection<int|string, array<string, mixed>>  $enrollmentsByUlid
     * @param  Collection<int|string, array<string, mixed>>  $componentsByUlid
     * @param  Collection<int|string, array<string, mixed>>  $attemptsByUlid
     * @return list<array<string, mixed>>
     */
    private function events(array $rowsIn, Organization $destination, User $actor, Collection $classesByUlid, Collection $enrollmentsByUlid, Collection $componentsByUlid, Collection $attemptsByUlid): array
    {
        if ($rowsIn === []) {
            return [];
        }

        $lookups = $this->ulidLookups(HigherEducationScoreEvent::class, collect($rowsIn)->pluck('ulid'), $destination);
        $enrollmentIds = $enrollmentsByUlid->pluck('existing_id')->filter();
        /** @var array<string, list<HigherEducationScoreEvent>> $pool */
        $pool = [];

        if ($enrollmentIds->isNotEmpty()) {
            $matchedByUlid = $lookups['existing']->pluck('id')->all();

            foreach (HigherEducationScoreEvent::query()->where('organization_id', $destination->getKey())->whereIn('enrollment_id', $enrollmentIds)->orderBy('id')->get() as $candidate) {
                if (! in_array($candidate->getKey(), $matchedByUlid, true)) {
                    $pool[$this->eventKey($candidate->enrollment_id, $candidate->subject, $candidate->component_id, $candidate->exam_attempt_id, $candidate->action, [
                        $candidate->previous_status, $candidate->previous_value, $candidate->previous_portfolio_points,
                        $candidate->new_status, $candidate->new_value, $candidate->new_portfolio_points, $candidate->max_score,
                    ], $candidate->operation_ulid, $candidate->created_at->format('Y-m-d H:i:s'), $candidate->justification, $candidate->reason)][] = $candidate;
                }
            }
        }

        return array_values(collect($rowsIn)->map(function (array $row) use ($classesByUlid, $enrollmentsByUlid, $componentsByUlid, $attemptsByUlid, $lookups, $actor, &$pool): array {
            $class = $classesByUlid->get($row['class_ulid']);
            $enrollment = $enrollmentsByUlid->get($row['enrollment_ulid']);
            $component = $row['component_ulid'] === null ? null : $componentsByUlid->get($row['component_ulid']);
            $attempt = $row['exam_attempt_ulid'] === null ? null : $attemptsByUlid->get($row['exam_attempt_ulid']);

            if ($this->isDeleted($class) || $this->isDeleted($enrollment) || $this->isDeleted($component) || $this->isDeleted($attempt)) {
                return $this->inheritedDeletedRow($row['ulid']);
            }

            $parentsUsable = $class !== null && $enrollment !== null
                && in_array($class['classification'], ['new', 'existing'], true) && in_array($enrollment['classification'], ['new', 'existing'], true)
                && ($row['component_ulid'] === null || ($component !== null && in_array($component['classification'], ['new', 'existing', 'conflict'], true)))
                && ($row['exam_attempt_ulid'] === null || ($attempt !== null && in_array($attempt['classification'], ['new', 'existing', 'conflict'], true)));

            if (! $parentsUsable) {
                return ['ulid' => $row['ulid'], 'classification' => 'invalid', 'reason' => $this->t('A unidade, o aluno, a prova ou a tentativa desta linha do histórico não pode ser restaurado.')];
            }

            if (($component['classification'] ?? null) === 'conflict' || ($attempt['classification'] ?? null) === 'conflict') {
                return ['ulid' => $row['ulid'], 'classification' => 'conflict', 'reason' => $this->t('Pertence a uma prova ou tentativa que já existe nesta conta com outros dados: nada é gravado debaixo dela.')];
            }

            $match = $lookups['existing']->get($row['ulid']);

            if ($match !== null) {
                $diverges = $match->subject !== $row['subject'] || $match->action !== $row['action']
                    || ! $this->same($match->new_value, $row['new_value']) || $match->new_status !== $row['new_status'];

                return ['ulid' => $row['ulid'], 'classification' => $diverges ? 'conflict' : 'existing', 'reason' => $diverges ? $this->conflictReason() : null, 'existing_id' => $match->getKey()];
            }

            $enrollmentId = isset($enrollment['existing_id']) ? (int) $enrollment['existing_id'] : null;
            $componentId = isset($component['existing_id']) ? (int) $component['existing_id'] : null;
            $attemptId = isset($attempt['existing_id']) ? (int) $attempt['existing_id'] : null;
            $parentsKnown = $enrollmentId !== null && ($row['component_ulid'] === null || $componentId !== null) && ($row['exam_attempt_ulid'] === null || $attemptId !== null);

            if ($parentsKnown) {
                $key = $this->eventKey($enrollmentId, $row['subject'], $componentId, $attemptId, $row['action'], [
                    $row['previous_status'], $row['previous_value'], $row['previous_portfolio_points'],
                    $row['new_status'], $row['new_value'], $row['new_portfolio_points'], $row['max_score'],
                ], $row['operation_ulid'], Carbon::parse($row['created_at'])->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s'), $row['justification'], $row['reason']);

                if (($pool[$key] ?? []) !== []) {
                    $same = array_shift($pool[$key]);

                    return ['ulid' => $row['ulid'], 'classification' => 'existing', 'reason' => null, 'existing_id' => $same->getKey()];
                }
            }

            return [
                ...Arr::except($row, ['recorded_by_email', 'justification', 'reason']), 'classification' => 'new', 'reason' => null,
                'preserve_ulid' => ! $lookups['elsewhere']->has($row['ulid']),
                'recorded_by' => $this->resolveAuthor($row['recorded_by_email'] ?? null, $actor),
            ];
        })->all());
    }

    /**
     * @param  list<int|float|string|null>  $values  status/value pairs, in a fixed order
     */
    private function eventKey(int $enrollmentId, string $subject, ?int $componentId, ?int $attemptId, string $action, array $values, ?string $operation, string $moment, ?string $justification, ?string $reason): string
    {
        $normalised = array_map(fn (int|float|string|null $value): string => $value === null ? '' : (is_numeric($value) ? bcadd(DecimalString::from($value), '0', 2) : (string) $value), $values);

        return implode('|', [$enrollmentId, $subject, $componentId ?? '', $attemptId ?? '', $action, ...$normalised, $operation ?? '', $moment, md5((string) $justification), md5((string) $reason)]);
    }

    /**
     * O mesmo ficheiro restaurado duas vezes: o primeiro restauro pode ter dado ulids novos às
     * tentativas, mas conserva o momento em que foram registadas. Uma a uma, por esta ordem:
     *
     * 1. a mesma inscrição e o mesmo momento de registo, com os mesmos dados — é igual;
     * 2. a mesma inscrição e o mesmo momento, com outros dados (data, época, nota ou estado
     *    mudaram depois) — é a mesma, em conflito;
     * 3. a mesma inscrição, época, data, estado e nota — é igual (recurso, sem o momento);
     * 4. a mesma inscrição, época e data, quando a da conta ou a do ficheiro foi corrigida ou
     *    anulada — é a mesma, em conflito.
     *
     * Em conflito nada se acrescenta, senão uma tentativa anulada voltava a contar.
     *
     * @param  array<int, array<string, mixed>>  $rowsIn
     * @param  Collection<int, HigherEducationExamAttempt>  $candidates
     * @param  Collection<array-key, mixed>  $matchedByUlid
     * @param  Collection<int|string, array<string, mixed>>  $enrollmentsByUlid
     * @param  array<string, true>  $changedInFile
     * @return array{0: array<string, int>, 1: array<string, int>} iguais e divergentes, por ulid do ficheiro
     */
    private function pairAttempts(array $rowsIn, Collection $candidates, Collection $matchedByUlid, Collection $enrollmentsByUlid, array $changedInFile): array
    {
        $changedHere = $candidates->isEmpty() ? [] : HigherEducationScoreEvent::query()
            ->whereIn('exam_attempt_id', $candidates->pluck('id')->all())
            ->whereIn('action', ['exam_corrected', 'exam_annulled', 'exam_restored'])
            ->pluck('exam_attempt_id')->flip()->all();

        $sameMoment = fn (HigherEducationExamAttempt $candidate, array $row): bool => ($row['created_at'] ?? null) !== null
            && $candidate->created_at?->format('Y-m-d H:i:s') === Carbon::parse($row['created_at'])->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s');
        $sameSitting = fn (HigherEducationExamAttempt $candidate, array $row): bool => $candidate->season === $row['season']
            && $candidate->taken_on?->toDateString() === $row['taken_on'];
        $sameResult = fn (HigherEducationExamAttempt $candidate, array $row): bool => $candidate->status === $row['status']
            && $this->same($candidate->score, $row['score']);

        /** @var list<array{0: bool, 1: \Closure(HigherEducationExamAttempt, array<string, mixed>): bool}> $rules é igual?, e quando emparelha */
        $rules = [
            [true, fn (HigherEducationExamAttempt $candidate, array $row): bool => $sameMoment($candidate, $row) && $sameSitting($candidate, $row) && $sameResult($candidate, $row)],
            [false, $sameMoment],
            [true, fn (HigherEducationExamAttempt $candidate, array $row): bool => $sameSitting($candidate, $row) && $sameResult($candidate, $row)],
            [false, fn (HigherEducationExamAttempt $candidate, array $row): bool => $sameSitting($candidate, $row)
                && ($candidate->status === HigherEducationExamAttempt::STATUS_ANNULLED || isset($changedHere[$candidate->id]) || isset($changedInFile[$row['ulid']]))],
        ];
        $same = [];
        $diverged = [];
        $taken = [];

        foreach ($rules as [$equal, $matches]) {
            foreach ($rowsIn as $row) {
                $enrollmentId = $enrollmentsByUlid->get($row['enrollment_ulid'])['existing_id'] ?? null;

                if ($enrollmentId === null || $matchedByUlid->has($row['ulid']) || isset($same[$row['ulid']]) || isset($diverged[$row['ulid']])) {
                    continue;
                }

                $found = $candidates->first(fn (HigherEducationExamAttempt $candidate): bool => ! isset($taken[$candidate->id])
                    && $candidate->enrollment_id === (int) $enrollmentId && $matches($candidate, $row));

                if ($found === null) {
                    continue;
                }

                $taken[$found->id] = true;

                if ($equal) {
                    $same[$row['ulid']] = $found->id;
                } else {
                    $diverged[$row['ulid']] = $found->id;
                }
            }
        }

        return [$same, $diverged];
    }

    /**
     * As tentativas do ficheiro que foram corrigidas ou anuladas na origem.
     *
     * @param  array<string, mixed>  $canonical
     * @return array<string, true>
     */
    private function changedAttemptUlids(array $canonical): array
    {
        $changed = [];

        foreach ($canonical['higher_education_exam_attempts'] ?? [] as $row) {
            if ($row['status'] === HigherEducationExamAttempt::STATUS_ANNULLED) {
                $changed[(string) $row['ulid']] = true;
            }
        }

        foreach ($canonical['higher_education_score_events'] ?? [] as $event) {
            if (in_array($event['action'], ['exam_corrected', 'exam_annulled', 'exam_restored'], true)) {
                $changed[(string) $event['exam_attempt_ulid']] = true;
            }
        }

        return $changed;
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
