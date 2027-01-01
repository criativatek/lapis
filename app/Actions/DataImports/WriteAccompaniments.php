<?php

namespace App\Actions\DataImports;

use App\Actions\DataImports\Concerns\ResolvesWrittenReferences;
use App\Models\Accompaniment;
use App\Models\AccompanimentResponsibility;
use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionReview;
use App\Models\InterventionTargetType;
use App\Models\Organization;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\StudentEnrollmentService;
use Illuminate\Support\Carbon;

/**
 * Writes the `accompaniments` tier a validated backup's plan already classified
 * (schema v33). Only `new` rows are written; `unsupported` (an institution),
 * `existing`, `conflict` and `invalid` rows are skipped like everywhere else in
 * the pipeline.
 *
 * The professional is the account confirming the import (the plan only
 * classifies a row `new` after proving the file's `professional_email` is that
 * account's), and so is `assigned_by`. The texts are read from the canonical
 * snapshot by ulid — the plan rows, which reach the preview, never carry them.
 * A student the file does not carry and the destination does not have is created
 * with NO enrolment, with the identification the file embedded (or none).
 */
class WriteAccompaniments
{
    use ResolvesWrittenReferences;

    /**
     * Schema v36 — the accompaniments this restore wrote or found (new ∪ existing), by the
     * FILE's ulid (even when the ulid could not be preserved): the individual goals (v36,
     * WriteStudentGoals) and the measures anchored on the student (v35, writeMeasures) anchor
     * on them.
     *
     * @var array<string, int>
     */
    public array $idsByUlid = [];

    /**
     * Schema v50 (EE06) — the measures of those accompaniments this restore wrote or found, by the
     * FILE's ulid: the goals that name them are written later (WriteStudentGoals).
     *
     * @var array<string, int>
     */
    public array $measureIdsByUlid = [];

    public function __construct(protected StudentEnrollmentService $students) {}

    /**
     * @param  array<int, array<string, mixed>>  $rows  the plan rows
     * @param  array<int, array<string, mixed>>  $canonical  the snapshot's accompaniments
     * @param  array<string, int>  $studentsByUlid  the students this restore wrote or found (new ∪ existing)
     */
    public function write(array $rows, array $canonical, array $studentsByUlid, Organization $organization, User $actor): int
    {
        $details = collect($canonical)->keyBy('ulid');
        $created = 0;

        foreach ($rows as $row) {
            if ($row['classification'] === 'existing' && isset($row['existing_id'])) {
                $this->idsByUlid[(string) $row['ulid']] = (int) $row['existing_id'];
            }

            if ($row['classification'] !== 'new') {
                continue;
            }

            $detail = $details->get($row['ulid']);

            if ($detail === null) {
                continue;
            }

            $studentId = match ($row['student_source']) {
                'file' => $studentsByUlid[$row['student_ulid']] ?? null,
                'existing' => (int) $row['existing_student_id'],
                default => $this->createStudent($detail['student'], $organization),
            };

            if ($studentId === null) {
                continue;
            }

            $accompaniment = new Accompaniment;
            $accompaniment->forceFill([
                'ulid' => $this->writableUlid($row),
                'student_id' => $studentId,
                'user_id' => $actor->getKey(),
                'responsibility' => AccompanimentResponsibility::from($detail['responsibility']),
                'starts_on' => $detail['starts_on'],
                'ends_on' => $detail['ends_on'],
                'purpose' => $detail['purpose'],
                'shared_note' => $detail['shared_note'],
                'assigned_by' => $actor->getKey(),
                'ended_at' => $detail['ended_at'] === null ? null : Carbon::parse($detail['ended_at']),
                'ended_by' => $detail['ended_at'] === null ? null : $actor->getKey(),
            ]);
            $accompaniment->save();
            // Schema v45 — the whole list (a backup ≤44 has only the one above, which the
            // model already wrote as its single line).
            $accompaniment->syncResponsibilities($detail['responsibilities'] ?? [$detail['responsibility']]);
            $this->idsByUlid[(string) $row['ulid']] = (int) $accompaniment->getKey();
            $created++;
        }

        return $created;
    }

    /**
     * Schema v35 (E13, incremento F) — as medidas ancoradas no aluno, depois dos seus
     * acompanhamentos. Só as `new` do plano (pessoal, a mesma conta); a autoria e as
     * revisões passam a ser da conta que restaura — a única que existe numa conta
     * pessoal —, a estampa e o nível copiam-se TAL COMO ESTÃO (nunca se recalculam),
     * as disciplinas resolvem-se pelo ulid (uma que o destino não tem não se
     * restaura) e os responsáveis nomeados não viajam. Nunca disponível para
     * relatórios. Devolve quantas medidas escreveu.
     *
     * @param  array<int, array<string, mixed>>  $rows  as linhas do plano (`accompaniment_measures`), só percorridas
     * @param  array<int, array<string, mixed>>  $canonical  as linhas de `accompaniments` (com `measures`)
     * @param  array<string, int>  $subjectsByUlid
     */
    public function writeMeasures(array $rows, array $canonical, array $subjectsByUlid, User $actor): int
    {
        $details = collect($canonical)->flatMap(fn (array $row): array => $row['measures'] ?? [])->keyBy('ulid');
        $created = 0;

        foreach ($rows as $row) {
            if ($row['classification'] === 'existing' && isset($row['existing_id'])) {
                $this->measureIdsByUlid[(string) $row['ulid']] = (int) $row['existing_id'];
            }

            if ($row['classification'] !== 'new') {
                continue;
            }

            $detail = $details->get($row['ulid']);
            $accompanimentId = $row['existing_accompaniment_id'] ?? $this->idsByUlid[(string) $row['accompaniment_ulid']] ?? null;
            $accompaniment = $accompanimentId === null ? null : Accompaniment::query()->whereKey((int) $accompanimentId)->first();

            if ($detail === null || $accompaniment === null || (int) $accompaniment->user_id !== (int) $actor->getKey()) {
                continue;
            }

            $measure = new Intervention;
            $measure->forceFill([
                'ulid' => $this->writableUlid($row),
                'class_id' => null,
                'student_id' => $accompaniment->student_id,
                'accompaniment_id' => $accompaniment->getKey(),
                'enrollment_id' => null,
                'target_type' => InterventionTargetType::Student,
                'domain_relation' => InterventionDomainRelation::None,
                'intervention_type' => $detail['intervention_type'],
                'intervention_type_label' => $detail['intervention_type_label'],
                'purpose' => $detail['purpose'],
                'motive_code' => $detail['motive_code'],
                'motive_label' => $detail['motive_label'],
                'strategy_code' => $detail['strategy_code'],
                'strategy_label' => $detail['strategy_label'],
                'objective' => $detail['objective'],
                'frequency' => $detail['frequency'],
                'tracking_indicator' => $detail['tracking_indicator'],
                'application_context' => $detail['application_context'],
                'class_guidance' => $detail['class_guidance'] ?? null,
                // Schema v50 (EE06) — o conteúdo de uma adaptação curricular.
                'curricular_changes' => $detail['curricular_changes'] ?? null,
                'curricular_expectations' => $detail['curricular_expectations'] ?? null,
                'curricular_assessment' => $detail['curricular_assessment'] ?? null,
                'title' => $detail['title'],
                'description' => $detail['description'],
                'description_source' => InterventionDescriptionSource::Manual,
                'status' => $detail['status'],
                'started_on' => $detail['started_on'],
                'expected_end_on' => $detail['expected_end_on'],
                'review_on' => $detail['review_on'],
                'concluded_on' => $detail['concluded_on'],
                'support_measure_level' => $detail['support_measure_level'],
                'support_measure_code' => $detail['support_measure_code'],
                'evaluation_adaptation_code' => $detail['evaluation_adaptation_code'],
                'legal_mapping_source' => $detail['legal_mapping_source'],
                'legal_framework_code' => $detail['legal_framework_code'],
                'available_for_reports' => false,
                'include_in_report' => false,
                'created_by' => $actor->getKey(),
            ])->save();

            $this->measureIdsByUlid[(string) $row['ulid']] = (int) $measure->getKey();

            foreach ($detail['support_measures'] as $pair) {
                $measure->supportMeasures()->create([
                    'support_measure_level' => $pair['level'],
                    'support_measure_code' => $pair['code'],
                    'legal_mapping_source' => $pair['legal_mapping_source'],
                    'legal_framework_code' => $pair['legal_framework_code'],
                ]);
            }

            $subjectIds = array_values(array_filter(array_map(
                fn (string $ulid): ?int => $subjectsByUlid[$ulid] ?? (($id = Subject::query()->where('ulid', $ulid)->value('id')) === null ? null : (int) $id),
                $detail['subject_ulids'],
            )));
            $measure->subjects()->sync(array_values(array_unique($subjectIds)));

            foreach ($detail['reviews'] as $review) {
                $taken = InterventionReview::query()->withoutGlobalScopes()->where('ulid', $review['ulid'])->exists();
                $written = new InterventionReview;
                $written->forceFill([
                    'ulid' => $taken ? null : $review['ulid'],
                    'intervention_id' => $measure->getKey(),
                    'reviewed_on' => $review['reviewed_on'],
                    'effectiveness' => $review['effectiveness'],
                    'implementation' => $review['implementation'],
                    'adequacy' => $review['adequacy'],
                    'decision' => $review['decision'],
                    'notes' => $review['notes'],
                    'reviewed_by' => $actor->getKey(),
                ])->save();
            }

            $created++;
        }

        return $created;
    }

    /**
     * @param  array{ulid: string, pseudonym_code: string, display_name: string|null, birth_date?: string|null}  $embedded
     */
    private function createStudent(array $embedded, Organization $organization): int
    {
        $taken = Student::query()->where('pseudonym_code', $embedded['pseudonym_code'])->exists();
        $ulidTaken = Student::query()->withoutGlobalScopes()->where('ulid', $embedded['ulid'])->exists();

        $student = new Student;
        $student->forceFill([
            'ulid' => $ulidTaken ? null : $embedded['ulid'],
            // The code is unique per organization; a collision with another student
            // gets a fresh one rather than failing the restore.
            'pseudonym_code' => $taken ? $this->students->newPseudonymCode() : $embedded['pseudonym_code'],
        ]);
        $student->save();

        if ($embedded['display_name'] !== null) {
            $student->identity()->create([
                'organization_id' => $organization->getKey(),
                'display_name' => $embedded['display_name'],
                // Schema v62 — absent in an older file.
                'birth_date' => $embedded['birth_date'] ?? null,
            ]);
        }

        return (int) $student->getKey();
    }
}
