<?php

namespace App\Actions\Accompaniments\Goals;

use App\Models\GoalReviewDecision;
use App\Models\StudentGoal;
use App\Models\StudentGoalReview;
use App\Models\User;
use App\Services\Audit\AuditLog;

/**
 * Regista uma revisão datada de um objetivo: a decisão e o seu fundamento. NUNCA muda o
 * estado do objetivo — «concluir» ou «suspender» registam a decisão; mudar o estado é um
 * ato próprio (ChangeStudentGoalStatus). A auditoria leva só o código da decisão.
 */
class ReviewStudentGoal
{
    public function __construct(protected AuditLog $audit) {}

    public function review(StudentGoal $goal, User $by, GoalReviewDecision $decision, ?string $grounds, string $on): StudentGoalReview
    {
        $grounds = $grounds === null ? '' : trim($grounds);

        $review = new StudentGoalReview;
        $review->forceFill([
            'organization_id' => $goal->organization_id,
            'student_goal_id' => $goal->getKey(),
            'reviewed_on' => $on,
            'decision' => $decision,
            'grounds' => $grounds === '' ? null : $grounds,
            'reviewed_by' => $by->getKey(),
        ])->save();

        $this->audit->record(
            'student_goal.reviewed',
            $goal,
            causer: $by,
            summary: __('Objetivo individual revisto.'),
            properties: ['decision' => $decision->value, 'reviews' => $goal->reviews()->count()],
        );

        return $review;
    }
}
