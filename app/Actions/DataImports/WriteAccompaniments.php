<?php

namespace App\Actions\DataImports;

use App\Actions\DataImports\Concerns\ResolvesWrittenReferences;
use App\Models\Accompaniment;
use App\Models\AccompanimentResponsibility;
use App\Models\Organization;
use App\Models\Student;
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
     * FILE's ulid: the individual goals anchor on them (WriteStudentGoals).
     *
     * @var array<string, int>
     */
    public array $idsByUlid = [];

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
            $this->idsByUlid[(string) $row['ulid']] = (int) $accompaniment->getKey();
            $created++;
        }

        return $created;
    }

    /**
     * @param  array{ulid: string, pseudonym_code: string, display_name: string|null}  $embedded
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
            ]);
        }

        return (int) $student->getKey();
    }
}
