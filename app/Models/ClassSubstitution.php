<?php

namespace App\Models;

use App\Support\Sharing\InstrumentSharing;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Uma substituição numa turma: diz que a ligação de uma pessoa em `class_teachers` existe por
 * causa de uma substituição temporária ou de uma passagem de testemunho, e até quando.
 *
 * NÃO DÁ ACESSO. Quem dá acesso é a ligação (`class_teachers`), com um papel que já existia
 * (`ClassSubstitutionKind::role()`); esta linha só a explica e marca o fim. O acesso cessa
 * quando a ligação é apagada — por decisão de alguém, ou por o fim efetivo ter passado
 * (`App\Services\Classes\ClassSubstitutions::expireDue()`).
 *
 * `ends_on` é o ÚLTIMO DIA de acesso, inclusivo, no dia civil da organização da turma.
 * `expected_end_on` é só o fim previsto: gera uma pendência, nunca retira acesso.
 *
 * Sem `organization_id` e sem filtro global, como `class_teachers`: quem lê parte sempre de
 * turmas já filtradas pela organização.
 *
 * @property int $id
 * @property string $ulid
 * @property int $class_id
 * @property int $user_id
 * @property ClassSubstitutionKind $kind
 * @property Carbon $starts_on
 * @property Carbon|null $expected_end_on
 * @property Carbon|null $ends_on
 * @property Carbon|null $ended_at
 * @property ClassSubstitutionEndReason|null $end_reason
 * @property int|null $created_by
 * @property int|null $ended_by
 */
#[Fillable(['class_id', 'user_id', 'kind', 'starts_on', 'expected_end_on', 'ends_on', 'ended_at', 'end_reason', 'created_by', 'ended_by'])]
class ClassSubstitution extends Model
{
    use HasUlids;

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

    protected static function booted(): void
    {
        // Quem passa a substituto em vigor numa turma deixa de sustentar as partilhas que tinha
        // feito dos elementos dela, de vez (InstrumentSharing).
        static::created(function (self $substitution): void {
            if ($substitution->kind === ClassSubstitutionKind::Temporary && $substitution->ended_at === null) {
                app(InstrumentSharing::class)->revokeForLostClass((int) $substitution->user_id, (int) $substitution->class_id, 'substitution_started');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'kind' => ClassSubstitutionKind::class,
            'starts_on' => 'date',
            'expected_end_on' => 'date',
            'ends_on' => 'date',
            'ended_at' => 'datetime',
            'end_reason' => ClassSubstitutionEndReason::class,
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

    public function isCurrent(): bool
    {
        return $this->ended_at === null;
    }

    /** O fim efetivo já passou: o último dia de acesso foi antes de `$today`. */
    public function isDueOn(CarbonInterface $today): bool
    {
        return $this->isCurrent()
            && $this->ends_on !== null
            && $this->ends_on->toDateString() < $today->toDateString();
    }
}
