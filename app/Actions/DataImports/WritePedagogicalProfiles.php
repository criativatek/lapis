<?php

namespace App\Actions\DataImports;

use App\Actions\DataImports\Concerns\ResolvesWrittenReferences;
use App\Models\Accompaniment;
use App\Models\ExternalActivityKind;
use App\Models\StudentExternalActivity;
use App\Models\StudentPedagogicalProfile;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Escreve os `student_pedagogical_profiles` que o plano classificou como `new` (schema v39),
 * DEPOIS dos alunos e dos acompanhamentos. Só numa organização pessoal (o plano já o
 * garantiu) e sempre em nome da conta que confirma: é ela a autora das partes restauradas.
 *
 * Nunca escreve por cima: se, entretanto, o aluno já tiver perfil, a linha fica por escrever.
 * As atividades voltam com o seu ulid quando ele está livre; senão recebem um novo.
 */
class WritePedagogicalProfiles
{
    use ResolvesWrittenReferences;

    /**
     * @param  array<int, array<string, mixed>>  $rows  the plan rows
     * @param  array<int, array<string, mixed>>  $canonical  the snapshot's profiles
     * @param  array<string, int>  $studentsByUlid  the file's students this restore wrote or found, by the file's ulid
     * @param  array<string, int>  $accompanimentsByUlid  the accompaniments this restore wrote or found, by the file's ulid
     */
    public function write(array $rows, array $canonical, array $studentsByUlid, array $accompanimentsByUlid, User $actor): int
    {
        $details = collect($canonical)->keyBy('ulid');
        $created = 0;

        foreach ($rows as $row) {
            if ($row['classification'] !== 'new') {
                continue;
            }

            $detail = $details->get($row['ulid']);
            $studentId = $detail === null ? null : $this->studentId($row, $studentsByUlid, $accompanimentsByUlid, $actor);

            if ($detail === null || $studentId === null || StudentPedagogicalProfile::query()->where('student_id', $studentId)->exists()) {
                continue;
            }

            $activities = $detail['activities'] ?? [];
            $profile = new StudentPedagogicalProfile;
            $profile->forceFill([
                'ulid' => $this->writableUlid($row),
                'student_id' => $studentId,
                'interests' => $detail['interests'] ?? null,
                'interests_updated_by' => ($detail['interests'] ?? null) === null ? null : $actor->getKey(),
                'interests_updated_at' => $this->instant($detail['interests'] ?? null, $detail['interests_updated_at'] ?? null),
                'strengths' => $detail['strengths'] ?? null,
                'strengths_updated_by' => ($detail['strengths'] ?? null) === null ? null : $actor->getKey(),
                'strengths_updated_at' => $this->instant($detail['strengths'] ?? null, $detail['strengths_updated_at'] ?? null),
                'activities_updated_by' => $activities === [] ? null : $actor->getKey(),
                'activities_updated_at' => $activities === [] ? null : $this->instant('', $detail['activities_updated_at'] ?? null),
                'lock_version' => 0,
                'created_by' => $actor->getKey(),
            ])->save();

            $fresh = array_flip($row['fresh_activity_ulids'] ?? []);

            foreach (array_values($activities) as $position => $activity) {
                $record = new StudentExternalActivity;
                $record->forceFill([
                    'ulid' => isset($fresh[$activity['ulid']]) ? null : $activity['ulid'],
                    'student_pedagogical_profile_id' => $profile->getKey(),
                    'kind' => ExternalActivityKind::from($activity['kind']),
                    'label' => $activity['label'],
                    'weekday' => $activity['weekday'] ?? null,
                    'starts_at' => $activity['starts_at'] ?? null,
                    'ends_at' => $activity['ends_at'] ?? null,
                    'note' => $activity['note'] ?? null,
                    'position' => $position,
                    'created_by' => $actor->getKey(),
                ])->save();
            }

            $created++;
        }

        return $created;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, int>  $studentsByUlid
     * @param  array<string, int>  $accompanimentsByUlid
     */
    private function studentId(array $row, array $studentsByUlid, array $accompanimentsByUlid, User $actor): ?int
    {
        return match ($row['student_source'] ?? null) {
            'file' => $studentsByUlid[(string) $row['student_ulid']] ?? null,
            'existing' => isset($row['existing_student_id']) ? (int) $row['existing_student_id'] : null,
            'accompaniment' => $this->viaAccompaniment((string) $row['accompaniment_ulid'], $accompanimentsByUlid, $actor),
            default => null,
        };
    }

    /**
     * @param  array<string, int>  $accompanimentsByUlid
     */
    private function viaAccompaniment(string $ulid, array $accompanimentsByUlid, User $actor): ?int
    {
        $id = $accompanimentsByUlid[$ulid] ?? null;

        if ($id === null) {
            return null;
        }

        $studentId = Accompaniment::query()->whereKey($id)->where('user_id', $actor->getKey())->value('student_id');

        return $studentId === null ? null : (int) $studentId;
    }

    /** A data do ficheiro quando a parte tem texto; sem data no ficheiro, agora. */
    private function instant(?string $text, ?string $at): ?Carbon
    {
        if ($text === null) {
            return null;
        }

        return $at === null ? Carbon::now() : Carbon::parse($at);
    }
}
