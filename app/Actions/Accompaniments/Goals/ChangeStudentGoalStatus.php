<?php

namespace App\Actions\Accompaniments\Goals;

use App\Models\GoalStatus;
use App\Models\StudentGoal;
use App\Models\User;
use App\Services\Audit\AuditLog;

/**
 * Muda o estado de um objetivo — SEMPRE por decisão expressa de quem acompanha. Nada
 * mais muda o estado: nem uma observação, nem o prazo, nem uma revisão (mesmo «concluir»).
 * A data do estado é a que a pessoa indica (por omissão, hoje na organização).
 */
class ChangeStudentGoalStatus
{
    public function __construct(protected AuditLog $audit) {}

    public function change(StudentGoal $goal, User $by, GoalStatus $status, string $on): StudentGoal
    {
        $from = $goal->status;

        if ($from === $status && $goal->status_changed_on?->toDateString() === $on) {
            return $goal;
        }

        $goal->forceFill([
            'status' => $status,
            'status_changed_on' => $on,
            'status_changed_by' => $by->getKey(),
            'updated_by' => $by->getKey(),
        ])->save();

        $this->audit->record(
            'student_goal.status_changed',
            $goal,
            causer: $by,
            summary: __('Estado de um objetivo individual alterado.'),
            properties: ['from' => $from->value, 'to' => $status->value],
        );

        return $goal;
    }
}
