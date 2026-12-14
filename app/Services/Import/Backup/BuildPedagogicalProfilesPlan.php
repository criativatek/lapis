<?php

namespace App\Services\Import\Backup;

use App\Models\Accompaniment;
use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\StudentExternalActivity;
use App\Models\StudentPedagogicalProfile;
use App\Models\User;
use App\Services\Import\Backup\Concerns\ResolvesBackupReferences;
use App\Support\Students\AbsorbedStudents;
use Illuminate\Support\Collection;

/**
 * Schema v39 (E13, contributo 1, decisão 5) — o plano dos `student_pedagogical_profiles`: o
 * perfil pedagógico dos alunos do ficheiro, só com as partes que o exportador escreveu.
 *
 * As mesmas regras dos objetivos individuais e das sínteses: numa INSTITUIÇÃO não se restaura
 * (o perfil é da organização e de quem trabalha hoje com o aluno; um ficheiro pessoal não o
 * escreve por cima) — `unsupported`, com o motivo; numa organização PESSOAL volta só para a
 * mesma conta. O aluno resolve-se, por esta ordem:
 *   1. um aluno do ficheiro que este restauro escreve ou encontra (`students`);
 *   2. o aluno de um acompanhamento do ficheiro que este restauro escreve (o escritor lê-o
 *      pelo acompanhamento) ou encontra;
 *   3. um aluno que já existe no destino com esse ulid.
 * Sem nenhum destes, a linha é `invalid`.
 *
 * NUNCA DUPLICA NEM FUNDE: o mesmo ulid, ou um aluno que já tem perfil no destino, é
 * `existing` — o perfil que lá está fica como está. As linhas do plano não levam texto: o
 * escritor lê-o do instantâneo canónico pelo ulid.
 */
class BuildPedagogicalProfilesPlan
{
    use ResolvesBackupReferences;

    /**
     * @param  array<int, array<string, mixed>>  $rowsIn
     * @param  Collection<string, array<string, mixed>>  $studentsByUlid  as linhas do plano dos alunos do ficheiro
     * @param  array<int, array<string, mixed>>  $canonicalAccompaniments  os acompanhamentos do instantâneo canónico
     * @param  array<int, array<string, mixed>>  $accompanimentRows  as linhas do plano dos acompanhamentos
     * @return array{rows: array{student_pedagogical_profiles: array<int, array<string, mixed>>}}
     */
    public function build(array $rowsIn, Organization $destination, User $actor, Collection $studentsByUlid, array $canonicalAccompaniments, array $accompanimentRows): array
    {
        if ($rowsIn === []) {
            return ['rows' => ['student_pedagogical_profiles' => []]];
        }

        if ($destination->type !== OrganizationType::Personal) {
            return ['rows' => ['student_pedagogical_profiles' => collect($rowsIn)->map(fn (array $row): array => [
                'ulid' => $row['ulid'],
                'classification' => 'unsupported',
                'reason' => $this->t('Numa instituição os perfis pedagógicos não se restauram: são da organização e de quem trabalha hoje com o aluno.'),
            ])->values()->all()]];
        }

        $ulids = collect($rowsIn)->pluck('ulid');
        $existingByUlid = StudentPedagogicalProfile::query()->where('organization_id', $destination->getKey())->whereIn('ulid', $ulids)->pluck('id', 'ulid');
        $elsewhere = $this->ulidOrganizationsElsewhere(StudentPedagogicalProfile::class, $ulids, $destination->getKey());
        $activityUlids = collect($rowsIn)->flatMap(fn (array $row): array => array_column($row['activities'] ?? [], 'ulid'))->values();
        $activitiesTaken = $activityUlids->isEmpty() ? collect() : StudentExternalActivity::withoutGlobalScope('organization')->whereIn('ulid', $activityUlids)->pluck('ulid')->flip();

        // Um aluno unido a outro entretanto (MergeStudents) resolve-se para o que ficou.
        $studentIdsByUlid = AbsorbedStudents::idsByUlid((int) $destination->getKey(), collect($rowsIn)->pluck('student_ulid'));

        // O aluno de cada acompanhamento do ficheiro, e o que o plano decidiu dele.
        $accompanimentPlan = collect($accompanimentRows)->keyBy('ulid');
        $existingAccompanimentStudents = Accompaniment::query()
            ->whereIn('id', $accompanimentPlan->whereIn('classification', ['existing', 'conflict'])->pluck('existing_id')->filter()->values())
            ->pluck('student_id', 'id');
        $viaAccompaniment = [];

        foreach ($canonicalAccompaniments as $accompaniment) {
            $studentUlid = $accompaniment['student']['ulid'] ?? null;
            $plan = $accompanimentPlan->get((string) ($accompaniment['ulid'] ?? ''));

            if (! is_string($studentUlid) || $plan === null || isset($viaAccompaniment[$studentUlid])) {
                continue;
            }

            if (in_array($plan['classification'], ['existing', 'conflict'], true) && isset($plan['existing_id'])) {
                $studentId = $existingAccompanimentStudents->get((int) $plan['existing_id']);

                if ($studentId !== null) {
                    $viaAccompaniment[$studentUlid] = ['source' => 'existing', 'student_id' => (int) $studentId];
                }
            } elseif ($plan['classification'] === 'new') {
                $known = $plan['existing_student_id'] ?? null;
                $viaAccompaniment[$studentUlid] = $known !== null
                    ? ['source' => 'existing', 'student_id' => (int) $known]
                    : ['source' => 'accompaniment', 'accompaniment_ulid' => (string) $plan['ulid']];
            }
        }

        // Os alunos já conhecidos que já têm perfil no destino: o perfil que lá está fica.
        $knownIds = collect($rowsIn)->map(function (array $row) use ($studentsByUlid, $studentIdsByUlid, $viaAccompaniment): ?int {
            $file = $studentsByUlid->get($row['student_ulid']);

            return match (true) {
                $file !== null && $file['classification'] === 'existing' => (int) ($file['existing_id'] ?? 0),
                ($viaAccompaniment[$row['student_ulid']]['source'] ?? null) === 'existing' => (int) $viaAccompaniment[$row['student_ulid']]['student_id'],
                $studentIdsByUlid->has($row['student_ulid']) => (int) $studentIdsByUlid->get($row['student_ulid']),
                default => null,
            };
        })->filter()->values();
        $withProfile = $knownIds->isEmpty() ? collect() : StudentPedagogicalProfile::query()->whereIn('student_id', $knownIds)->pluck('id', 'student_id');

        $rows = collect($rowsIn)->map(function (array $row) use ($actor, $existingByUlid, $elsewhere, $activitiesTaken, $studentsByUlid, $studentIdsByUlid, $viaAccompaniment, $withProfile): array {
            $ulid = $row['ulid'];

            // 1. O autor primeiro — antes de qualquer coisa do destino.
            if ($this->resolveAuthor($row['author_email'] ?? null, $actor) === null) {
                return ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('Este perfil pedagógico foi escrito por outra conta e não é restaurado.')];
            }

            // 2. O mesmo ulid já nesta organização.
            if ($existingByUlid->has($ulid)) {
                return ['ulid' => $ulid, 'classification' => 'existing', 'reason' => null, 'existing_id' => (int) $existingByUlid->get($ulid)];
            }

            // 3. O aluno.
            $studentUlid = (string) $row['student_ulid'];
            $file = $studentsByUlid->get($studentUlid);
            $student = match (true) {
                $file !== null && $file['classification'] === 'new' => ['source' => 'file'],
                $file !== null && $file['classification'] === 'existing' => ['source' => 'existing', 'student_id' => (int) ($file['existing_id'] ?? 0)],
                isset($viaAccompaniment[$studentUlid]) => $viaAccompaniment[$studentUlid],
                $studentIdsByUlid->has($studentUlid) => ['source' => 'existing', 'student_id' => (int) $studentIdsByUlid->get($studentUlid)],
                default => null,
            };

            if ($student === null || ($student['source'] === 'existing' && (int) $student['student_id'] === 0)) {
                return ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('O aluno deste perfil pedagógico não pôde ser restaurado: o perfil também não.')];
            }

            // 4. Um aluno que já tem perfil: fica o que lá está (nunca se funde nem se duplica).
            if ($student['source'] === 'existing' && $withProfile->has((int) $student['student_id'])) {
                return ['ulid' => $ulid, 'classification' => 'existing', 'reason' => null, 'existing_id' => (int) $withProfile->get((int) $student['student_id'])];
            }

            return [
                'ulid' => $ulid,
                'classification' => 'new',
                'reason' => null,
                'preserve_ulid' => ! $elsewhere->has($ulid),
                'student_source' => $student['source'],
                'student_ulid' => $studentUlid,
                'existing_student_id' => $student['student_id'] ?? null,
                'accompaniment_ulid' => $student['accompaniment_ulid'] ?? null,
                'fresh_activity_ulids' => array_values(array_filter(
                    array_column($row['activities'] ?? [], 'ulid'),
                    fn (string $activityUlid): bool => $activitiesTaken->has($activityUlid),
                )),
            ];
        })->values()->all();

        return ['rows' => ['student_pedagogical_profiles' => $rows]];
    }
}
