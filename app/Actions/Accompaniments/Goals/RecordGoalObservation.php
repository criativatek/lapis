<?php

namespace App\Actions\Accompaniments\Goals;

use App\Models\Accompaniment;
use App\Models\StudentGoal;
use App\Models\StudentGoalObservation;
use App\Models\User;
use App\Services\Audit\AuditLog;

/**
 * Regista uma observação datada num objetivo (dois toques: um nível e «Registar»). Nunca
 * substitui outra, nunca muda o estado do objetivo, nunca calcula uma pontuação. Quem
 * chama já autorizou (StudentGoalPolicy::write) e validou (StudentGoalRules::observation).
 *
 * A auditoria leva só contagens — nunca o valor, o nível nem a nota.
 */
class RecordGoalObservation
{
    public function __construct(protected AuditLog $audit) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function record(StudentGoal $goal, User $by, array $data): StudentGoalObservation
    {
        $note = trim((string) ($data['note'] ?? ''));
        $value = $data['value'] ?? null;

        $observation = new StudentGoalObservation;
        $observation->forceFill([
            'organization_id' => $goal->organization_id,
            'student_goal_id' => $goal->getKey(),
            'observed_on' => ($data['observed_on'] ?? null) ?: Accompaniment::tenantToday()->toDateString(),
            'value' => $value === null || $value === '' ? null : (string) $value,
            'scale_level' => ($data['scale_level'] ?? null) ?: null,
            'autonomy_level' => ($data['autonomy_level'] ?? null) ?: null,
            'performance' => ($data['performance'] ?? null) ?: null,
            'note' => $note === '' ? null : $note,
            // Do Diário (decisão 4): a sessão em que a apreciação foi feita. Os pedidos da
            // página do objetivo nunca a trazem (StudentGoalRules não a deixa passar).
            'timetable_activity_session_id' => isset($data['timetable_activity_session_id']) ? (int) $data['timetable_activity_session_id'] : null,
            'created_by' => $by->getKey(),
        ])->save();

        $this->audit->record(
            'student_goal.observation_added',
            $goal,
            causer: $by,
            summary: __('Observação registada num objetivo individual.'),
            properties: ['observations' => $goal->observations()->count()],
        );

        return $observation;
    }

    /**
     * Anular uma observação registada por engano: só o seu autor (o controlador
     * verifica), e fica na auditoria que houve uma anulação, sem conteúdo.
     */
    public function remove(StudentGoal $goal, StudentGoalObservation $observation, User $by): void
    {
        $observation->delete();

        $this->audit->record(
            'student_goal.observation_removed',
            $goal,
            causer: $by,
            summary: __('Observação anulada num objetivo individual.'),
            properties: ['observations' => $goal->observations()->count()],
        );
    }
}
