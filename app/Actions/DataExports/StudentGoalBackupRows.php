<?php

namespace App\Actions\DataExports;

use App\Models\StudentGoal;
use App\Models\StudentGoalObservation;
use App\Models\StudentGoalReview;
use App\Models\User;

/**
 * Schema v36 (E13, EE10) — os objetivos individuais QUE O EXPORTADOR CRIOU, com as
 * observações e as revisões que ele próprio registou. Nunca os de um colega, nem as
 * observações ou revisões de outra pessoa num objetivo seu: a exportação pessoal leva o
 * que a pessoa escreveu.
 *
 * Nunca leva `id`, `organization_id`, `student_id`, `created_by` nem ids de utilizadores:
 * o objetivo aponta para o seu acompanhamento (`accompaniment_ulid`, que viaja na coleção
 * `accompaniments` do mesmo ficheiro — o aluno resolve-se por ele), o autor viaja como o
 * email do exportador e os responsáveis reduzem-se a «o exportador é responsável».
 * Uma referência a uma sessão do diário só viaja quando a sessão é do exportador (é a única
 * que o ficheiro pode trazer).
 *
 * Schema v37: `worked_in_occurrence_ulids` — as sessões do diário DO EXPORTADOR em que o
 * objetivo foi trabalhado (a ligação restaura-se onde a sessão existir).
 *
 * Schema v40: `continued_from_goal_ulid` — o objetivo de que este é a continuação
 * (§10.19), só quando esse objetivo também viaja no ficheiro (é do exportador); senão null.
 * O restauro liga-o depois de escrever todos os objetivos, ou deixa-o sem ligação.
 *
 * Schema v50 (EE06): `measure_ulids` — as medidas que servem o objetivo, só as que viajam no
 * mesmo ficheiro. Na importação, ligam-se onde a medida existir e disser respeito ao aluno.
 *
 * Os textos são do próprio e viajam em claro no ficheiro, como o resto da exportação
 * pessoal (os acompanhamentos, os sumários).
 */
class StudentGoalBackupRows
{
    /**
     * @return list<array<string, mixed>>
     */
    public function for(User $user): array
    {
        $goals = StudentGoal::query()
            ->where('created_by', $user->getKey())
            ->with([
                'accompaniment:id,ulid',
                'continuedFrom:id,ulid,created_by',
                'responsibles:id',
                'observations' => fn ($query) => $query->where('created_by', $user->getKey())->with('session:id,ulid,user_id')->orderBy('observed_on')->orderBy('id'),
                'reviews' => fn ($query) => $query->where('reviewed_by', $user->getKey())->orderBy('reviewed_on')->orderBy('id'),
                // Schema v37: as sessões DO EXPORTADOR em que o objetivo foi trabalhado.
                // Schema v50 (EE06): as medidas que o servem — só as que este ficheiro pode trazer: as
                // dos acompanhamentos do exportador e as das turmas que ele leciona.
                'measures' => fn ($query) => $query->where(fn ($travels) => $travels
                    ->whereHas('accompaniment', fn ($anchor) => $anchor->where('user_id', $user->getKey()))
                    ->orWhereHas('schoolClass.teachers', fn ($teachers) => $teachers->whereKey($user->getKey())))
                    ->orderBy('interventions.id'),
                'workedInSessions' => fn ($query) => $query->where('timetable_activity_sessions.user_id', $user->getKey())->orderBy('timetable_activity_sessions.id'),
            ])
            ->orderBy('id')
            ->get();

        return array_values($goals->map(fn (StudentGoal $goal): array => [
            'ulid' => $goal->ulid,
            'accompaniment_ulid' => $goal->accompaniment->ulid,
            'author_email' => $user->email,
            'area' => $goal->area?->value,
            'description' => $goal->description,
            'initial_situation' => $goal->initial_situation,
            'expected_outcome' => $goal->expected_outcome,
            'starts_on' => $goal->starts_on->toDateString(),
            'due_on' => $goal->due_on?->toDateString(),
            'strategies' => $goal->strategies,
            'monitoring_criteria' => $goal->monitoring_criteria,
            'indicator_type' => $goal->indicator_type->value,
            'indicator_unit' => $goal->indicator_unit,
            'indicator_target' => $goal->indicator_target,
            'status' => $goal->status->value,
            'status_changed_on' => $goal->status_changed_on?->toDateString(),
            'share_with_class_teachers' => $goal->share_with_class_teachers,
            'exporter_responsible' => $goal->responsibles->contains(fn (User $responsible): bool => (int) $responsible->getKey() === (int) $user->getKey()),
            'observations' => $goal->observations->map(fn (StudentGoalObservation $observation): array => [
                'ulid' => $observation->ulid,
                'observed_on' => $observation->observed_on->toDateString(),
                'value' => $observation->value,
                'scale_level' => $observation->scale_level?->value,
                'autonomy_level' => $observation->autonomy_level?->value,
                'performance' => $observation->performance?->value,
                'note' => $observation->note,
                'occurrence_ulid' => $observation->session !== null && (int) $observation->session->user_id === (int) $user->getKey()
                    ? $observation->session->ulid
                    : null,
            ])->values()->all(),
            'worked_in_occurrence_ulids' => array_values($goal->workedInSessions->pluck('ulid')->all()),
            // Schema v50 (EE06) — as medidas que servem o objetivo.
            'measure_ulids' => array_values($goal->measures->pluck('ulid')->all()),
            // Schema v40 — a continuação (§10.19), só quando a origem também viaja.
            'continued_from_goal_ulid' => $goal->continuedFrom !== null && (int) $goal->continuedFrom->created_by === (int) $user->getKey()
                ? $goal->continuedFrom->ulid
                : null,
            'reviews' => $goal->reviews->map(fn (StudentGoalReview $review): array => [
                'ulid' => $review->ulid,
                'reviewed_on' => $review->reviewed_on->toDateString(),
                'decision' => $review->decision->value,
                'grounds' => $review->grounds,
            ])->values()->all(),
        ])->all());
    }
}
