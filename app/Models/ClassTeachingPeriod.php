<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Um período em que uma pessoa teve responsabilidade por uma turma, com o papel desse período.
 *
 * É O REGISTO HISTÓRICO de `class_teachers`, e só isso: `ended_at` nulo significa «em vigor» e
 * corresponde a uma linha de `class_teachers`; um período terminado é memória e NÃO dá acesso
 * a nada. Nenhuma política lê este modelo — «quem leciona hoje» pergunta-se sempre a
 * `SchoolClass::teachers()`.
 *
 * Não se escreve à mão: abre-se e fecha-se pelos eventos de `ClassTeacher`
 * (`App\Services\Classes\ClassTeachingHistory`).
 *
 * Sem `organization_id` e sem filtro global: a organização resolve-se pela turma, como em
 * `class_teachers`. Quem lê parte sempre de turmas já filtradas pela organização.
 *
 * @property int $id
 * @property int $class_id
 * @property int $user_id
 * @property string $role
 * @property Carbon $started_at
 * @property Carbon|null $ended_at
 * @property ClassTeachingStartReason $start_reason
 * @property ClassTeachingEndReason|null $end_reason
 * @property int|null $started_by
 * @property int|null $ended_by
 */
#[Fillable(['class_id', 'user_id', 'role', 'started_at', 'ended_at', 'start_reason', 'end_reason', 'started_by', 'ended_by'])]
class ClassTeachingPeriod extends Model
{
    /** Os papéis de quem leciona; o observador acompanha a turma, não a leciona. */
    public const TEACHING_ROLES = ['owner', 'co_teacher'];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'start_reason' => ClassTeachingStartReason::class,
            'end_reason' => ClassTeachingEndReason::class,
        ];
    }

    /**
     * @return BelongsTo<SchoolClass, $this>
     */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeCurrent(Builder $query): void
    {
        $query->whereNull('ended_at');
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeEnded(Builder $query): void
    {
        $query->whereNotNull('ended_at');
    }

    /**
     * O papel deste período por palavras. Um substituto e quem fica em passagem de testemunho
     * têm os papéis de sempre (`co_teacher`, `observer`); é a razão do início que os distingue.
     */
    public function roleLabel(): string
    {
        return match (true) {
            $this->start_reason === ClassTeachingStartReason::Substitution => 'Substituto(a)',
            $this->start_reason === ClassTeachingStartReason::Handover => 'Passagem de testemunho (consulta)',
            $this->role === 'owner' => 'Titular',
            $this->role === 'co_teacher' => 'Coprofessor(a)',
            default => 'Observador(a)',
        };
    }

    public function isCurrent(): bool
    {
        return $this->ended_at === null;
    }
}
