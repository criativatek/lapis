<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Uma revisão datada de um objetivo: a decisão (manter, reformular, concluir, suspender)
 * e o seu fundamento (texto cifrado). NUNCA automática e nunca muda o estado do objetivo
 * sozinha. Nenhum campo é atribuível em massa (ReviewStudentGoal usa `forceFill`).
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $student_goal_id
 * @property Carbon $reviewed_on
 * @property GoalReviewDecision $decision
 * @property string|null $grounds
 * @property int $reviewed_by
 * @property Carbon $created_at
 */
class StudentGoalReview extends Model
{
    use BelongsToOrganization, HasUlids;

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    protected function casts(): array
    {
        return [
            'reviewed_on' => 'date',
            'decision' => GoalReviewDecision::class,
            'grounds' => 'encrypted',
        ];
    }

    /**
     * @return BelongsTo<StudentGoal, $this>
     */
    public function goal(): BelongsTo
    {
        return $this->belongsTo(StudentGoal::class, 'student_goal_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
