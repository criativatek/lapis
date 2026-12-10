<?php

namespace App\Actions\DataExports;

use App\Models\Accompaniment;
use App\Models\Student;
use App\Models\StudentExternalActivity;
use App\Models\StudentPedagogicalProfile;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Schema v39 (E13, contributo 1, decisão 5; docs/domain-model.md §10.20) — os perfis
 * pedagógicos dos alunos que o ficheiro já leva (os das turmas do exportador e os dos seus
 * acompanhamentos), e de cada um SÓ O QUE O EXPORTADOR ESCREVEU POR ÚLTIMO: os interesses e as
 * potencialidades de que é o último autor, e as atividades que criou ou mudou por último. O
 * que um colega escreveu numa instituição não sai numa exportação pessoal. Um perfil sem
 * nenhuma parte do exportador não se escreve.
 *
 * O aluno viaja pelo `student_ulid` (na coleção `students` ou no bloco `student` de um
 * acompanhamento do mesmo ficheiro). O autor viaja como o email do exportador. Nunca `id`,
 * `organization_id`, `student_id` nem ids de utilizadores.
 */
class PedagogicalProfileBackupRows
{
    /**
     * @param  Collection<int, Student>  $students  os alunos das turmas do exportador
     * @return list<array<string, mixed>>
     */
    public function for(User $user, Collection $students): array
    {
        $studentIds = $students->pluck('id')
            ->merge(Accompaniment::query()->where('user_id', $user->getKey())->pluck('student_id'))
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($studentIds === []) {
            return [];
        }

        $mine = (int) $user->getKey();

        $profiles = StudentPedagogicalProfile::query()
            ->whereIn('student_id', $studentIds)
            ->with(['student:id,ulid', 'activities'])
            ->orderBy('id')
            ->get();

        $rows = [];

        foreach ($profiles as $profile) {
            $interests = (int) $profile->interests_updated_by === $mine ? $profile->interests : null;
            $strengths = (int) $profile->strengths_updated_by === $mine ? $profile->strengths : null;
            $activities = array_values($profile->activities
                ->filter(fn (StudentExternalActivity $activity): bool => (int) ($activity->updated_by ?? $activity->created_by) === $mine)
                ->map(fn (StudentExternalActivity $activity): array => [
                    'ulid' => $activity->ulid,
                    'kind' => $activity->kind->value,
                    'label' => $activity->label,
                    'weekday' => $activity->weekday,
                    'starts_at' => $activity->starts_at === null ? null : substr($activity->starts_at, 0, 5),
                    'ends_at' => $activity->ends_at === null ? null : substr($activity->ends_at, 0, 5),
                    'note' => $activity->note,
                ])
                ->all());

            if ($interests === null && $strengths === null && $activities === []) {
                continue;
            }

            $rows[] = [
                'ulid' => $profile->ulid,
                'student_ulid' => $profile->student->ulid,
                'author_email' => $user->email,
                'interests' => $interests,
                'interests_updated_at' => $interests === null ? null : $profile->interests_updated_at?->toIso8601String(),
                'strengths' => $strengths,
                'strengths_updated_at' => $strengths === null ? null : $profile->strengths_updated_at?->toIso8601String(),
                'activities_updated_at' => $activities === [] ? null : $profile->activities_updated_at?->toIso8601String(),
                'activities' => $activities,
            ];
        }

        return $rows;
    }
}
