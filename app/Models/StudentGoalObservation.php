<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Uma observação datada do progresso num objetivo (EE11). Nenhuma substitui outra.
 *
 * TRÊS LEITURAS SEPARADAS, nunca uma pontuação: o valor do indicador (`value` ou
 * `scale_level`, só o que o tipo do objetivo permite), a autonomia / necessidade de apoio
 * (`autonomy_level`) e a apreciação do desempenho (`performance`). A nota é texto cifrado
 * (evidência descrita, sem ficheiros). A referência a uma sessão do diário é opcional e
 * prepara o registo a partir do Diário (incremento seguinte).
 *
 * Nenhum campo é atribuível em massa: RecordGoalObservation define tudo com `forceFill`.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $student_goal_id
 * @property Carbon $observed_on
 * @property string|null $value
 * @property GoalScaleLevel|null $scale_level
 * @property GoalAutonomyLevel|null $autonomy_level
 * @property GoalPerformance|null $performance
 * @property string|null $note
 * @property int|null $timetable_activity_session_id
 * @property int $created_by
 * @property Carbon $created_at
 */
class StudentGoalObservation extends Model
{
    use BelongsToOrganization, HasUlids;

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    protected function casts(): array
    {
        return [
            'observed_on' => 'date',
            'value' => 'decimal:2',
            'scale_level' => GoalScaleLevel::class,
            'autonomy_level' => GoalAutonomyLevel::class,
            'performance' => GoalPerformance::class,
            'note' => 'encrypted',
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
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<TimetableActivitySession, $this>
     */
    public function session(): BelongsTo
    {
        return $this->belongsTo(TimetableActivitySession::class, 'timetable_activity_session_id');
    }
}
