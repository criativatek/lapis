<?php

namespace App\Services\Import\Backup;

use App\Models\Accompaniment;
use App\Models\Intervention;
use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\Student;
use App\Models\User;
use App\Services\Import\Backup\Concerns\ResolvesBackupReferences;
use App\Support\Students\AbsorbedStudents;
use Illuminate\Support\Collection;

/**
 * Schema v31 (E13) — the plan tier for `accompaniments`: the exporter's own
 * relations with the students they accompany.
 *
 * AN INSTITUTION'S ASSIGNMENTS ARE THE DESTINATION'S STATE, NEVER THE FILE'S.
 * Restoring into an INSTITUTIONAL organization restores none of them — each row is
 * `unsupported`, with the reason, and nothing about the student is created either.
 * Who accompanies whom in a school is decided by its head; a file the teacher kept
 * must not hand a student to somebody.
 *
 * INTO A PERSONAL ORGANIZATION they come back for the same account only: the
 * professional is checked FIRST, before anything in the destination (a row signed
 * by anyone but the account confirming would attach a student to someone else).
 * The student is resolved without needing an enrolment:
 *   1. a student the file also carries and that this plan restores (new or
 *      existing) — typically a student of one of the teacher's classes;
 *   2. a student already in the destination under that ulid;
 *   3. otherwise the student is CREATED from the identification embedded in the
 *      row — a student with no class, as the accompaniment itself would have made.
 *
 * NEVER OVERWRITES and NEVER DUPLICATES: the same ulid, or the same professional
 * + student + responsibilities + start, is `existing`.
 *
 * THE PREVIEW NEVER SEES THE TEXT. Plan rows carry no purpose, no shared note and
 * no name — the writer reads them from the canonical snapshot by ulid — so the
 * preview payload that reaches the browser stays free of what was written about a
 * child.
 */
class BuildAccompanimentsPlan
{
    use ResolvesBackupReferences;

    /**
     * @param  array<int, array<string, mixed>>  $rowsIn
     * @param  Collection<string, array<string, mixed>>  $studentsByUlid  the plan rows of the file's own students
     * @return array{rows: array{accompaniments: array<int, array<string, mixed>>, accompaniment_measures: array<int, array<string, mixed>>}}
     */
    public function build(array $rowsIn, Organization $destination, User $actor, Collection $studentsByUlid): array
    {
        if ($rowsIn === []) {
            return ['rows' => ['accompaniments' => [], 'accompaniment_measures' => []]];
        }

        if ($destination->type !== OrganizationType::Personal) {
            $rows = collect($rowsIn)->map(fn (array $row): array => [
                'ulid' => $row['ulid'],
                'classification' => 'unsupported',
                'reason' => $this->t('Numa instituição os acompanhamentos são atribuídos pelo responsável da organização: os do ficheiro não se restauram.'),
            ])->values()->all();

            return ['rows' => ['accompaniments' => $rows, 'accompaniment_measures' => $this->measureRows($rowsIn, $rows, $destination)]];
        }

        $ulids = collect($rowsIn)->pluck('ulid');
        $existingByUlid = Accompaniment::query()
            ->where('organization_id', $destination->getKey())
            ->whereIn('ulid', $ulids)
            ->get()
            ->keyBy('ulid');
        $elsewhere = $this->ulidOrganizationsElsewhere(Accompaniment::class, $ulids, $destination->getKey());
        $studentUlids = collect($rowsIn)->pluck('student.ulid');
        // Um aluno que entretanto foi unido a outro (MergeStudents) resolve-se para o que ficou.
        $studentIdsByUlid = AbsorbedStudents::idsByUlid((int) $destination->getKey(), $studentUlids);
        // A student this same file's source already put in the destination under a fresh
        // ulid (the source ulid belongs to another organization): recognised by its
        // pseudonym, like `classifyStudents()` does, so restoring twice finds it again.
        $studentsElsewhere = $this->ulidOrganizationsElsewhere(Student::class, $studentUlids, $destination->getKey());
        $studentIdsByCode = Student::query()
            ->where('organization_id', $destination->getKey())
            ->whereIn('pseudonym_code', collect($rowsIn)->pluck('student.pseudonym_code'))
            ->pluck('id', 'pseudonym_code');
        $mine = Accompaniment::query()
            ->where('organization_id', $destination->getKey())
            ->where('user_id', $actor->getKey())
            ->get()
            ->mapWithKeys(fn (Accompaniment $accompaniment): array => [$this->naturalKey(
                (int) $accompaniment->student_id,
                $accompaniment->responsibilityValues(),
                $accompaniment->starts_on->toDateString(),
            ) => $accompaniment->getKey()]);

        $rows = collect($rowsIn)->map(function (array $row) use ($actor, $studentsByUlid, $existingByUlid, $elsewhere, $studentIdsByUlid, $studentsElsewhere, $studentIdsByCode, $mine): array {
            $ulid = $row['ulid'];

            // 1. The professional first — before anything about the destination.
            if ($this->resolveAuthor($row['professional_email'] ?? null, $actor) === null) {
                return ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('Este acompanhamento foi registado por outra conta e não é restaurado: cada profissional tem os seus.')];
            }

            // 2. The same ulid already in this organization.
            $existing = $existingByUlid->get($ulid);

            if ($existing !== null) {
                if ((int) $existing->user_id !== (int) $actor->getKey()) {
                    // Neutral and decided without comparing content: no oracle.
                    return ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('Este acompanhamento não pode ser restaurado nesta conta.')];
                }

                // Schema v45: the whole list is compared (a backup ≤44 carries a list of one).
                $diverges = $existing->responsibilityValues() !== $this->responsibilitiesOf($row)
                    || $existing->starts_on->toDateString() !== $row['starts_on'];

                return [
                    'ulid' => $ulid, 'classification' => $diverges ? 'conflict' : 'existing',
                    'reason' => $diverges ? $this->conflictReason() : null, 'existing_id' => $existing->getKey(),
                ];
            }

            // 3. The student, WITHOUT needing an enrolment.
            $studentUlid = $row['student']['ulid'];
            $fileStudent = $studentsByUlid->get($studentUlid);
            $existingStudentId = $studentIdsByUlid->get($studentUlid)
                ?? ($studentsElsewhere->has($studentUlid) ? $studentIdsByCode->get($row['student']['pseudonym_code']) : null);

            if ($fileStudent !== null) {
                if (! in_array($fileStudent['classification'], ['new', 'existing'], true)) {
                    return ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('O aluno deste acompanhamento não pôde ser restaurado.')];
                }

                $source = 'file';
                $knownStudentId = $fileStudent['classification'] === 'existing' ? ($fileStudent['existing_id'] ?? null) : null;
            } elseif ($existingStudentId !== null) {
                $source = 'existing';
                $knownStudentId = (int) $existingStudentId;
            } else {
                $source = 'create';
                $knownStudentId = null;
            }

            // 4. The same accompaniment under a fresh ulid (idempotent clone).
            if ($knownStudentId !== null) {
                $match = $mine->get($this->naturalKey((int) $knownStudentId, $this->responsibilitiesOf($row), $row['starts_on']));

                if ($match !== null) {
                    return ['ulid' => $ulid, 'classification' => 'existing', 'reason' => null, 'existing_id' => $match];
                }
            }

            return [
                'ulid' => $ulid, 'classification' => 'new', 'reason' => null,
                'preserve_ulid' => ! $elsewhere->has($ulid),
                'student_source' => $source,
                'student_ulid' => $studentUlid,
                'existing_student_id' => $knownStudentId,
            ];
        })->values()->all();

        return ['rows' => ['accompaniments' => $rows, 'accompaniment_measures' => $this->measureRows($rowsIn, $rows, $destination)]];
    }

    /**
     * Schema v35 (E13, incremento F) — the measures anchored on the student travel
     * with their accompaniment and restore ONLY with it: into a personal organization,
     * for the same account. In an institution they are `unsupported`, with the reason;
     * a measure whose accompaniment is not restored is `invalid`. The same ulid already
     * in the destination (also a removed one) is `existing`: re-importing never
     * duplicates. The plan never carries the text: the writer reads it by ulid.
     *
     * @param  array<int, array<string, mixed>>  $rowsIn
     * @param  array<int, array<string, mixed>>  $accompanimentRows
     * @return list<array<string, mixed>>
     */
    private function measureRows(array $rowsIn, array $accompanimentRows, Organization $destination): array
    {
        $measureUlids = collect($rowsIn)->flatMap(fn (array $row): array => array_column($row['measures'] ?? [], 'ulid'))->values();

        if ($measureUlids->isEmpty()) {
            return [];
        }

        $parents = collect($accompanimentRows)->keyBy('ulid');
        $institution = $destination->type !== OrganizationType::Personal;
        $existing = $institution ? collect() : Intervention::withTrashed()
            ->where('organization_id', $destination->getKey())
            ->whereIn('ulid', $measureUlids)
            ->pluck('id', 'ulid');
        $elsewhere = $institution ? collect() : $this->ulidOrganizationsElsewhere(Intervention::class, $measureUlids, $destination->getKey());
        // Com ulids novos (o ficheiro veio de outra organização), a mesma medida reconhece-se
        // no acompanhamento já existente pelo início, tipo e título: reimportar não duplica.
        $parentIds = collect($accompanimentRows)->where('classification', 'existing')->pluck('existing_id')->filter()->values();
        $naturalKeys = $parentIds->isEmpty() ? collect() : Intervention::withTrashed()
            ->where('organization_id', $destination->getKey())
            ->whereIn('accompaniment_id', $parentIds)
            ->get(['id', 'accompaniment_id', 'started_on', 'intervention_type', 'title'])
            ->mapWithKeys(fn (Intervention $measure): array => [$this->measureKey((int) $measure->accompaniment_id, $measure->started_on->toDateString(), $measure->intervention_type?->value, $measure->title) => (int) $measure->getKey()]);
        $rows = [];

        foreach ($rowsIn as $row) {
            $parent = $parents->get($row['ulid']);

            foreach ($row['measures'] ?? [] as $measure) {
                $ulid = $measure['ulid'];

                if ($institution) {
                    $rows[] = ['ulid' => $ulid, 'classification' => 'unsupported', 'reason' => $this->t('Numa instituição as medidas de um acompanhamento não se restauram: acompanham o acompanhamento, que o responsável da organização atribui.')];
                } elseif (! in_array($parent['classification'] ?? null, ['new', 'existing'], true)) {
                    $rows[] = ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('O acompanhamento desta medida não é restaurado, e a medida também não.')];
                } elseif ($existing->has($ulid)) {
                    $rows[] = ['ulid' => $ulid, 'classification' => 'existing', 'reason' => null, 'existing_id' => (int) $existing->get($ulid)];
                } elseif ($parent['classification'] === 'existing'
                    && ($match = $naturalKeys->get($this->measureKey((int) ($parent['existing_id'] ?? 0), (string) $measure['started_on'], $measure['intervention_type'] ?? null, (string) $measure['title']))) !== null) {
                    $rows[] = ['ulid' => $ulid, 'classification' => 'existing', 'reason' => null, 'existing_id' => (int) $match];
                } else {
                    $rows[] = [
                        'ulid' => $ulid, 'classification' => 'new', 'reason' => null,
                        'preserve_ulid' => ! $elsewhere->has($ulid),
                        'accompaniment_ulid' => $row['ulid'],
                        'existing_accompaniment_id' => $parent['classification'] === 'existing' ? ($parent['existing_id'] ?? null) : null,
                    ];
                }
            }
        }

        return $rows;
    }

    private function measureKey(int $accompanimentId, string $startedOn, ?string $type, string $title): string
    {
        return $accompanimentId.'|'.substr($startedOn, 0, 10).'|'.($type ?? '').'|'.$title;
    }

    /**
     * @param  list<string>  $responsibilities
     */
    private function naturalKey(int $studentId, array $responsibilities, string $startsOn): string
    {
        return $studentId.'|'.implode('+', $responsibilities).'|'.substr($startsOn, 0, 10);
    }

    /**
     * The row's responsibilities, in the vocabulary's order (schema v45); a backup ≤44
     * carries the single `responsibility`.
     *
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    private function responsibilitiesOf(array $row): array
    {
        return Accompaniment::normaliseResponsibilities($row['responsibilities'] ?? [$row['responsibility']]);
    }
}
