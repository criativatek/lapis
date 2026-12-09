<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Um aluno participante de um apoio do horário, com as datas de entrada e de
 * saída (E13, EE08). A saída é inclusiva (`ends_on` é o último dia, como a
 * vigência da atividade): quem sai em D fica nas sessões até D e não nas
 * seguintes. O mesmo aluno pode entrar, sair e voltar a entrar: são linhas
 * diferentes.
 *
 * Quem pode ser participante decide-se no servidor, num sítio só
 * (`StudentAccess::maySupport`): um aluno de uma turma que o autor leciona, ou
 * que ele acompanha hoje.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $timetable_activity_id
 * @property int $student_id
 * @property Carbon $starts_on
 * @property Carbon|null $ends_on
 */
#[Fillable(['timetable_activity_id', 'student_id', 'starts_on', 'ends_on'])]
class TimetableActivityParticipant extends Model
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
            'starts_on' => 'date',
            'ends_on' => 'date',
        ];
    }

    /**
     * @return BelongsTo<TimetableActivity, $this>
     */
    public function activity(): BelongsTo
    {
        return $this->belongsTo(TimetableActivity::class, 'timetable_activity_id');
    }

    /**
     * @return BelongsTo<Student, $this>
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function isOn(string $date): bool
    {
        return $this->starts_on->toDateString() <= $date
            && ($this->ends_on === null || $this->ends_on->toDateString() >= $date);
    }

    /**
     * Participante na data dada (`Y-m-d`), entrada e saída inclusivas.
     *
     * @param  Builder<TimetableActivityParticipant>  $query
     * @return Builder<TimetableActivityParticipant>
     */
    public function scopeOn(Builder $query, string $date): Builder
    {
        return $query->whereDate('starts_on', '<=', $date)
            ->where(fn (Builder $inner) => $inner->whereNull('ends_on')->orWhereDate('ends_on', '>=', $date));
    }
}
