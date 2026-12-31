<?php

namespace App\Actions\DataImports;

use App\Actions\DataImports\Concerns\ResolvesWrittenReferences;
use App\Models\AcademicYear;
use App\Models\HigherEducationComponent;
use App\Models\HigherEducationComponentScore;
use App\Models\HigherEducationCorrection;
use App\Models\HigherEducationExamAttempt;
use App\Models\HigherEducationGrid;
use App\Models\HigherEducationGridCell;
use App\Models\HigherEducationGridItem;
use App\Models\HigherEducationGridStudent;
use App\Models\HigherEducationImprovement;
use App\Models\HigherEducationRegime;
use App\Models\HigherEducationScoreEvent;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Import\Backup\UnresolvedRestoreReferenceException;
use Illuminate\Support\Carbon;

/**
 * Schema v55 (Ensino Superior) — writes the regimes, the components, the scores, the
 * improvements and the exam attempts that the plan classified `new`, in that order, AFTER the
 * classes and the enrolments they point at. Insert-only: nothing that already exists is
 * rewritten, and every exam attempt travels and comes back, in the order of the file.
 *
 * The values are copied exactly as the file carries them (decimals as text, never recalculated);
 * the dates of creation and change are the ones of the file, and the recorder is the account that
 * restores only when the file says so (the plan decided), else empty. The justification of an
 * improvement is read from the canonical snapshot by enrolment — the plan rows never carry it.
 */
class WriteHigherEducation
{
    use ResolvesWrittenReferences;

    /**
     * @param  array<string, array<int, array<string, mixed>>>  $rows  the plan rows, by domain
     * @param  array<string, mixed>  $canonical  the snapshot (the justifications)
     * @param  array<string, int>  $classesByUlid
     * @param  array<string, int>  $enrollmentsByUlid
     * @return array{higher_education_regimes_created: int, higher_education_components_created: int, higher_education_component_scores_created: int, higher_education_improvements_created: int, higher_education_exam_attempts_created: int, higher_education_score_events_created: int, higher_education_corrections_created: int, higher_education_grids_created: int} the rows written
     */
    public function write(array $rows, array $canonical, array $classesByUlid, array $enrollmentsByUlid, Organization $organization, ?User $actor = null): array
    {
        $organizationId = (int) $organization->getKey();
        $counts = [
            'higher_education_regimes_created' => 0, 'higher_education_components_created' => 0, 'higher_education_component_scores_created' => 0,
            'higher_education_improvements_created' => 0, 'higher_education_exam_attempts_created' => 0, 'higher_education_score_events_created' => 0,
            'higher_education_corrections_created' => 0, 'higher_education_grids_created' => 0,
        ];
        // A backup ≤55 has no history: each cell it writes gets one line saying where its value came from.
        $importedFrom = (int) ($canonical['schema_version'] ?? 0);
        $needsOrigin = $importedFrom < 56;
        /** @var list<array{class: int, enrollment: int, subject: string, component: int|null, attempt: int|null, status: string|null, value: string|null, portfolio: string|null, max: string|null, moment: string}> $cells */
        $cells = [];
        /** @var array<int, HigherEducationComponent> $componentFacts */
        $componentFacts = [];

        /** @var array<string, int> $regimeIds the regimes this restore wrote or found, by the file's ulid */
        $regimeIds = [];

        foreach ($rows['higher_education_regimes'] ?? [] as $row) {
            if (isset($row['existing_id'], $row['ulid']) && in_array($row['classification'], ['existing', 'conflict'], true)) {
                $regimeIds[(string) $row['ulid']] = (int) $row['existing_id'];
            }

            if ($row['classification'] !== 'new') {
                continue;
            }

            $this->assertHigherEducationClass($row['class_ulid'], $classesByUlid);

            $regime = new HigherEducationRegime;
            $regime->timestamps = false;
            $regime->forceFill([
                'ulid' => $this->writableUlid($row), 'organization_id' => $organizationId,
                'class_id' => $this->resolveRequiredId($row['class_ulid'], $classesByUlid, 'turma do regime de avaliação'),
                'global_minimum' => $row['global_minimum'], 'improvement_max' => $row['improvement_max'], 'exam_minimum' => $row['exam_minimum'],
                'exam_max_score' => $row['exam_max_score'], 'portfolio_cap' => $row['portfolio_cap'], 'criteria' => $row['criteria'],
                // Schema v56: the revision of the file; a backup ≤55 never had one revised (1).
                'revision' => $row['revision'] ?? 1,
            ] + $this->moments($row))->save();
            $regimeIds[(string) $row['ulid']] = (int) $regime->getKey();
            $counts['higher_education_regimes_created']++;
        }

        /** @var array<string, int> $componentIds */
        $componentIds = [];

        foreach ($rows['higher_education_components'] ?? [] as $row) {
            if (isset($row['existing_id'], $row['ulid']) && in_array($row['classification'], ['existing', 'conflict'], true)) {
                $componentIds[(string) $row['ulid']] = (int) $row['existing_id'];
            }

            if ($row['classification'] !== 'new') {
                continue;
            }

            $component = new HigherEducationComponent;
            $component->timestamps = false;
            $component->forceFill([
                'ulid' => $this->writableUlid($row), 'organization_id' => $organizationId,
                'regime_id' => $this->resolveRequiredId($row['regime_ulid'], $regimeIds, 'regime da prova'),
                'label' => $row['label'], 'position' => $row['position'], 'weight' => $row['weight'], 'minimum_value' => $row['minimum_value'],
                'minimum_base' => $row['minimum_base'], 'max_score' => $row['max_score'], 'allows_portfolio' => $row['allows_portfolio'],
            ] + $this->moments($row))->save();
            $componentIds[(string) $row['ulid']] = (int) $component->getKey();
            $counts['higher_education_components_created']++;
        }

        foreach ($rows['higher_education_component_scores'] ?? [] as $row) {
            if ($row['classification'] !== 'new') {
                continue;
            }

            $score = new HigherEducationComponentScore;
            $score->timestamps = false;
            $score->forceFill([
                'organization_id' => $organizationId,
                'component_id' => $this->resolveRequiredId($row['component_ulid'], $componentIds, 'prova da classificação'),
                'enrollment_id' => $this->resolveRequiredId($row['enrollment_ulid'], $enrollmentsByUlid, 'inscrição da classificação'),
                'score' => $row['score'], 'status' => $row['status'], 'portfolio_points' => $row['portfolio_points'], 'recorded_by' => $row['recorded_by'],
                'raw_points' => $row['raw_points'] ?? null, 'raw_max' => $row['raw_max'] ?? null,
            ] + $this->moments($row))->save();
            $counts['higher_education_component_scores_created']++;
            $component = $componentFacts[(int) $score->component_id] ??= HigherEducationComponent::query()->with('regime')->findOrFail($score->component_id);
            $cells[] = [
                'class' => (int) $component->regime->class_id,
                'enrollment' => (int) $score->enrollment_id, 'subject' => HigherEducationScoreEvent::SUBJECT_SCORE, 'component' => (int) $score->component_id, 'attempt' => null,
                'status' => $row['status'], 'value' => $row['score'], 'portfolio' => $row['portfolio_points'],
                'max' => $component->max_score, 'moment' => (string) $score->created_at,
            ];
        }

        $justifications = [];

        foreach ($canonical['higher_education_improvements'] ?? [] as $improvement) {
            $justifications[(string) $improvement['enrollment_ulid']] = (string) $improvement['justification'];
        }

        foreach ($rows['higher_education_improvements'] ?? [] as $row) {
            if ($row['classification'] !== 'new') {
                continue;
            }

            $improvement = new HigherEducationImprovement;
            $improvement->timestamps = false;
            $improvement->forceFill([
                'organization_id' => $organizationId,
                'class_id' => $this->resolveRequiredId($row['class_ulid'], $classesByUlid, 'turma da melhoria de nota'),
                'enrollment_id' => $this->resolveRequiredId($row['enrollment_ulid'], $enrollmentsByUlid, 'inscrição da melhoria de nota'),
                'value' => $row['value'], 'justification' => $justifications[(string) $row['enrollment_ulid']] ?? '', 'recorded_by' => $row['recorded_by'],
            ] + $this->moments($row))->save();
            $counts['higher_education_improvements_created']++;
            $cells[] = [
                'class' => (int) $improvement->class_id, 'enrollment' => (int) $improvement->enrollment_id, 'subject' => HigherEducationScoreEvent::SUBJECT_IMPROVEMENT,
                'component' => null, 'attempt' => null, 'status' => null, 'value' => $row['value'], 'portfolio' => null, 'max' => null,
                'moment' => (string) $improvement->created_at, 'justification' => $improvement->justification,
            ];
        }

        /** @var array<string, int> $attemptIds the attempts this restore wrote or found, by the file's ulid */
        $attemptIds = [];
        $regimeMaximums = HigherEducationRegime::query()->whereIn('class_id', array_values($classesByUlid))->pluck('exam_max_score', 'class_id');

        foreach ($rows['higher_education_exam_attempts'] ?? [] as $row) {
            if (isset($row['existing_id'], $row['ulid']) && in_array($row['classification'], ['existing', 'conflict'], true)) {
                $attemptIds[(string) $row['ulid']] = (int) $row['existing_id'];
            }

            if ($row['classification'] !== 'new') {
                continue;
            }

            $attempt = new HigherEducationExamAttempt;
            $attempt->timestamps = false;
            $attempt->forceFill([
                'ulid' => $this->writableUlid($row), 'organization_id' => $organizationId,
                'class_id' => $this->resolveRequiredId($row['class_ulid'], $classesByUlid, 'turma da tentativa de exame'),
                'enrollment_id' => $this->resolveRequiredId($row['enrollment_ulid'], $enrollmentsByUlid, 'inscrição da tentativa de exame'),
                'season' => $row['season'], 'taken_on' => $row['taken_on'], 'score' => $row['score'], 'status' => $row['status'], 'recorded_by' => $row['recorded_by'],
                'raw_points' => $row['raw_points'] ?? null, 'raw_max' => $row['raw_max'] ?? null,
            ] + $this->moments($row))->save();
            $attemptIds[(string) $row['ulid']] = (int) $attempt->getKey();
            $counts['higher_education_exam_attempts_created']++;
            $cells[] = [
                'class' => (int) $attempt->class_id, 'enrollment' => (int) $attempt->enrollment_id, 'subject' => HigherEducationScoreEvent::SUBJECT_EXAM,
                'component' => null, 'attempt' => (int) $attempt->getKey(), 'status' => $row['status'], 'value' => $row['score'], 'portfolio' => null,
                'max' => $regimeMaximums->get((int) $attempt->class_id), 'moment' => (string) $attempt->created_at, 'season' => $row['season'],
            ];
        }

        /** @var array<string, array{id: int, class_id: int, enrollment_id: int}> $eventIds the events this restore wrote, by the file's ulid */
        $eventIds = [];
        $counts['higher_education_score_events_created'] = $this->writeEvents($rows['higher_education_score_events'] ?? [], $canonical, $organization, $classesByUlid, $enrollmentsByUlid, $componentIds, $attemptIds, $eventIds);

        $counts['higher_education_corrections_created'] = $this->writeCorrections($rows['higher_education_corrections'] ?? [], $canonical, $organization, $classesByUlid, $enrollmentsByUlid);

        $counts['higher_education_grids_created'] = $this->writeGrids($rows['higher_education_grids'] ?? [], $organization, $classesByUlid, $enrollmentsByUlid, $componentIds, $attemptIds, $eventIds);

        if ($needsOrigin) {
            $counts['higher_education_score_events_created'] += $this->writeOrigins($cells, $importedFrom, $organization, $actor);
        }

        return $counts;
    }

    /**
     * Schema v58 — as retificações. Os valores anteriores vêm do ficheiro validado, por ulid: nunca passam pela pré-visualização.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $canonical
     * @param  array<string, int>  $classesByUlid
     * @param  array<string, int>  $enrollmentsByUlid
     */
    private function writeCorrections(array $rows, array $canonical, Organization $organization, array $classesByUlid, array $enrollmentsByUlid): int
    {
        $texts = [];
        foreach ($canonical['higher_education_corrections'] ?? [] as $correction) {
            $texts[(string) $correction['ulid']] = $correction;
        }

        $created = 0;
        foreach ($rows as $row) {
            if ($row['classification'] !== 'new') {
                continue;
            }

            $source = $texts[(string) $row['ulid']];
            $correction = new HigherEducationCorrection;
            $correction->timestamps = false;
            $correction->forceFill([
                'ulid' => $this->writableUlid($row), 'organization_id' => (int) $organization->getKey(),
                'class_id' => $this->resolveRequiredId($row['class_ulid'], $classesByUlid, 'turma da retificação'),
                'enrollment_id' => $row['enrollment_ulid'] === null ? null : $this->resolveRequiredId($row['enrollment_ulid'], $enrollmentsByUlid, 'inscrição da retificação'),
                'kind' => $row['kind'], 'previous' => $source['previous'], 'new' => $source['new'], 'reason' => $source['reason'],
                'recorded_by' => $row['recorded_by'], 'created_at' => Carbon::parse($row['created_at'])->setTimezone((string) config('app.timezone')),
            ])->save();
            $created++;
        }

        return $created;
    }

    /**
     * Schema v59 — cada grelha `new` entra inteira: questões, células e estados. A ligação à linha do
     * histórico que a confirmação escreveu refaz-se pela linha que esta restauração escreveu (mesmo com o
     * ulid regenerado) ou, se essa linha já estava no destino, pelo ulid; só sem nenhuma das duas a
     * classificação passa a contar como lançada à mão, e substituí-la volta a pedir confirmação.
     *
     * @param  array<int, array<string, mixed>>  $gridRows
     * @param  array<string, int>  $classesByUlid
     * @param  array<string, int>  $enrollmentsByUlid
     * @param  array<string, int>  $componentIds
     * @param  array<string, int>  $attemptIds
     * @param  array<string, array{id: int, class_id: int, enrollment_id: int}>  $eventIds  the score events this restore wrote, by the file's ulid
     */
    private function writeGrids(array $gridRows, Organization $organization, array $classesByUlid, array $enrollmentsByUlid, array $componentIds, array $attemptIds, array $eventIds = []): int
    {
        $organizationId = (int) $organization->getKey();
        $written = 0;

        foreach ($gridRows as $row) {
            if ($row['classification'] !== 'new') {
                continue;
            }

            $classId = $this->resolveRequiredId($row['class_ulid'], $classesByUlid, 'unidade da grelha de correção');
            $componentId = $row['component_ulid'] === null ? null : ($componentIds[(string) $row['component_ulid']]
                ?? HigherEducationComponent::query()->where('ulid', $row['component_ulid'])->value('id'));
            if ($row['component_ulid'] !== null && $componentId === null) {
                throw UnresolvedRestoreReferenceException::for('prova da grelha de correção');
            }

            $grid = new HigherEducationGrid;
            $grid->timestamps = false;
            $grid->forceFill([
                'ulid' => $this->writableUlid($row), 'organization_id' => $organizationId, 'class_id' => $classId,
                'component_id' => $componentId, 'season' => $row['season'], 'applied_on' => $row['applied_on'], 'revision' => $row['revision'],
                'confirmed_at' => $row['confirmed_at'] === null ? null : Carbon::parse($row['confirmed_at'])->setTimezone((string) config('app.timezone')),
                'confirmed_by' => $row['confirmed_by'],
            ] + $this->moments($row))->save();
            $written++;

            $itemIds = [];
            foreach ($row['items'] as $item) {
                $model = new HigherEducationGridItem;
                $model->forceFill([
                    'ulid' => HigherEducationGridItem::query()->withoutGlobalScope('organization')->where('ulid', $item['ulid'])->exists() ? null : $item['ulid'],
                    'organization_id' => $organizationId, 'grid_id' => $grid->id, 'position' => $item['position'],
                    'group_label' => $item['group_label'], 'label' => $item['label'], 'max_points' => $item['max_points'],
                    'criterion_note' => $item['criterion_note'],
                ])->save();
                $itemIds[(string) $item['ulid']] = (int) $model->getKey();
            }

            foreach ($row['cells'] as $cell) {
                (new HigherEducationGridCell)->forceFill([
                    'organization_id' => $organizationId, 'grid_id' => $grid->id, 'item_id' => $itemIds[(string) $cell['item_ulid']],
                    'enrollment_id' => $this->resolveRequiredId($cell['enrollment_ulid'], $enrollmentsByUlid, 'inscrição da grelha de correção'),
                    'state' => $cell['state'], 'points' => $cell['points'], 'version' => $cell['version'], 'updated_by' => $cell['updated_by'],
                ])->save();
            }

            foreach ($row['students'] as $student) {
                $enrollmentId = $this->resolveRequiredId($student['enrollment_ulid'], $enrollmentsByUlid, 'inscrição da grelha de correção');
                $transferred = $student['transferred_event_ulid'] === null ? null : ($eventIds[(string) $student['transferred_event_ulid']] ?? null);

                (new HigherEducationGridStudent)->forceFill([
                    'organization_id' => $organizationId, 'grid_id' => $grid->id,
                    'enrollment_id' => $enrollmentId,
                    'status' => $student['status'], 'version' => $student['version'], 'updated_by' => $student['updated_by'],
                    'comment' => $student['comment'], 'comment_version' => $student['comment_version'],
                    // O evento que esta mesma restauração escreveu (o ulid do ficheiro pode ter sido regenerado,
                    // se já existia noutra conta) ou, se já estava no destino, o desta unidade com esse ulid.
                    // (só um evento da mesma unidade e da mesma inscrição: um ficheiro adulterado não liga a outra).
                    'transferred_event_id' => $student['transferred_event_ulid'] === null ? null
                        : ($transferred !== null && $transferred['class_id'] === $classId && $transferred['enrollment_id'] === $enrollmentId
                            ? $transferred['id']
                            : HigherEducationScoreEvent::query()->where('class_id', $classId)->where('enrollment_id', $enrollmentId)->where('ulid', $student['transferred_event_ulid'])->value('id')),
                    'transferred_attempt_id' => $student['transferred_attempt_ulid'] === null ? null : ($attemptIds[(string) $student['transferred_attempt_ulid']] ?? null),
                ])->save();
            }
        }

        return $written;
    }

    /**
     * Um regime do superior só entra numa unidade de um ano do Ensino Superior: nunca num ano da escola.
     *
     * @param  array<string, int>  $classesByUlid
     */
    private function assertHigherEducationClass(string $classUlid, array $classesByUlid): void
    {
        $classId = $this->resolveRequiredId($classUlid, $classesByUlid, 'turma do regime de avaliação');
        $level = AcademicYear::query()->whereKey(SchoolClass::query()->whereKey($classId)->value('academic_year_id'))->value('education_level');

        if (($level instanceof \BackedEnum ? $level->value : $level) !== 'higher') {
            throw UnresolvedRestoreReferenceException::for('ano do Ensino Superior da turma do regime de avaliação');
        }
    }

    /**
     * Schema v56 — the history of the file, in the order of the file (the revision of a cell is the last id),
     * appended and never rewritten. Reasons and justifications come from the snapshot, by the line's ulid.
     *
     * @param  array<int, array<string, mixed>>  $eventRows
     * @param  array<string, mixed>  $canonical
     * @param  array<string, int>  $classesByUlid
     * @param  array<string, int>  $enrollmentsByUlid
     * @param  array<string, int>  $componentIds
     * @param  array<string, int>  $attemptIds
     * @param  array<string, array{id: int, class_id: int, enrollment_id: int}>  $eventIds  filled with the events written, by the file's ulid
     */
    private function writeEvents(array $eventRows, array $canonical, Organization $organization, array $classesByUlid, array $enrollmentsByUlid, array $componentIds, array $attemptIds, array &$eventIds = []): int
    {
        $texts = [];

        foreach ($canonical['higher_education_score_events'] ?? [] as $event) {
            $texts[(string) $event['ulid']] = ['justification' => $event['justification'] ?? null, 'reason' => $event['reason'] ?? null];
        }

        $written = 0;

        foreach ($eventRows as $row) {
            if ($row['classification'] !== 'new') {
                continue;
            }

            $event = new HigherEducationScoreEvent;
            $event->timestamps = false;
            $event->forceFill([
                'ulid' => $this->writableUlid($row), 'organization_id' => (int) $organization->getKey(),
                'class_id' => $this->resolveRequiredId($row['class_ulid'], $classesByUlid, 'unidade do histórico das classificações'),
                'enrollment_id' => $this->resolveRequiredId($row['enrollment_ulid'], $enrollmentsByUlid, 'inscrição do histórico das classificações'),
                'subject' => $row['subject'],
                'component_id' => $this->resolveRequiredId($row['component_ulid'], $componentIds, 'prova do histórico das classificações'),
                'exam_attempt_id' => $this->resolveRequiredId($row['exam_attempt_ulid'], $attemptIds, 'tentativa do histórico das classificações'),
                'action' => $row['action'],
                'previous_status' => $row['previous_status'], 'previous_value' => $row['previous_value'], 'previous_portfolio_points' => $row['previous_portfolio_points'],
                'new_status' => $row['new_status'], 'new_value' => $row['new_value'], 'new_portfolio_points' => $row['new_portfolio_points'], 'max_score' => $row['max_score'],
                'justification' => $texts[(string) $row['ulid']]['justification'] ?? null, 'reason' => $texts[(string) $row['ulid']]['reason'] ?? null,
                'operation_ulid' => $row['operation_ulid'], 'recorded_by' => $row['recorded_by'],
                'created_at' => Carbon::parse((string) $row['created_at'])->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s'),
            ])->save();
            $eventIds[(string) $row['ulid']] = ['id' => (int) $event->getKey(), 'class_id' => (int) $event->class_id, 'enrollment_id' => (int) $event->enrollment_id];
            $written++;
        }

        return $written;
    }

    /**
     * A backup ≤55 carries no history. Each cell the restore wrote gets ONE line — «importado de cópia
     * (esquema N)» — so its current value has an identifiable origin. It records the value as it is
     * and never changes one: the cell was written before, with the file's own value.
     *
     * @param  list<array<string, mixed>>  $cells
     */
    private function writeOrigins(array $cells, int $importedFrom, Organization $organization, ?User $actor): int
    {
        $reason = "Importado de cópia (esquema {$importedFrom})";
        $written = 0;

        foreach ($cells as $cell) {
            $event = new HigherEducationScoreEvent;
            $event->timestamps = false;
            $event->forceFill([
                'organization_id' => (int) $organization->getKey(), 'class_id' => $cell['class'], 'enrollment_id' => $cell['enrollment'],
                'subject' => $cell['subject'], 'component_id' => $cell['component'], 'exam_attempt_id' => $cell['attempt'], 'action' => 'imported',
                'new_status' => $cell['status'], 'new_value' => $cell['value'], 'new_portfolio_points' => $cell['portfolio'], 'max_score' => $cell['max'],
                // A justificação da melhoria já é texto cifrado da própria célula; aqui só vai a origem.
                'justification' => $cell['subject'] === HigherEducationScoreEvent::SUBJECT_IMPROVEMENT ? ($cell['justification'] ?? null) : null,
                'reason' => $reason,
                'recorded_by' => $actor?->getKey(), 'created_at' => $cell['moment'],
            ])->save();
            $written++;
        }

        return $written;
    }

    /**
     * The dates of the file, as wall-clock in the app's time zone; now when the file has none.
     *
     * @param  array<string, mixed>  $row
     * @return array{created_at: string, updated_at: string}
     */
    private function moments(array $row): array
    {
        $format = fn (mixed $value): ?string => is_string($value) && $value !== ''
            ? Carbon::parse($value)->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s')
            : null;
        $createdAt = $format($row['created_at'] ?? null) ?? Carbon::now()->format('Y-m-d H:i:s');

        return ['created_at' => $createdAt, 'updated_at' => $format($row['updated_at'] ?? null) ?? $createdAt];
    }
}
