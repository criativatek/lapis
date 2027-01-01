<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Um encerramento de conta que ficou PENDENTE porque um ficheiro não pôde ser eliminado.
 *
 * Enquanto está `pending`, o encerramento definitivo não está concluído: a conta não foi
 * anonimizada, continua bloqueada (`EnsureUserIsActive`) e o agendamento volta a tentar. Uma
 * tentativa que elimina tudo conclui o encerramento e passa a linha a `resolved`; a confirmação
 * no Backoffice passa-a a `confirmed`, com quem confirmou e quando.
 *
 * TABELA DA PLATAFORMA, sem organização: só o Backoffice a lê, como as outras filas da
 * plataforma. Sem texto livre: `failures` são referências técnicas controladas
 * (`ClosureFileFailure`), nunca caminhos nem nomes de ficheiros. Os campos escrevem-se só pelas
 * ações (`forceFill`). Nunca se apaga à mão.
 *
 * @property int $id
 * @property string $ulid
 * @property int $user_id
 * @property AccountClosureIncidentStatus $status
 * @property int $attempts
 * @property int $student_photos_failed
 * @property int $evaluation_sheet_files_failed
 * @property list<array{kind: string, record_id: int, disk: string, reason: string, error_class: string|null}>|null $failures
 * @property Carbon $first_failed_at
 * @property Carbon $last_failed_at
 * @property Carbon $last_attempt_at
 * @property Carbon|null $resolved_at
 * @property Carbon|null $confirmed_at
 * @property int|null $confirmed_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class AccountClosureIncident extends Model
{
    use HasUlids;

    /** Quantas referências de ficheiros se guardam por tentativa: as contagens dizem o total. */
    public const MAX_FAILURE_REFERENCES = 50;

    protected static function booted(): void
    {
        static::updating(function (self $incident): void {
            $from = $incident->getOriginal('status');
            $to = $incident->status;

            // Só se avança: pendente → resolvido → confirmado. Uma confirmação é definitiva.
            if ($from === AccountClosureIncidentStatus::Confirmed
                || ($from === AccountClosureIncidentStatus::Resolved && $to === AccountClosureIncidentStatus::Pending)) {
                throw new LogicException('Um encerramento resolvido não volta atrás.');
            }
        });
        static::deleting(fn (): never => throw new LogicException('Os encerramentos pendentes não se apagam.'));
    }

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => AccountClosureIncidentStatus::class,
            'failures' => 'array',
            'first_failed_at' => 'datetime',
            'last_failed_at' => 'datetime',
            'last_attempt_at' => 'datetime',
            'resolved_at' => 'datetime',
            'confirmed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function isPending(): bool
    {
        return $this->status === AccountClosureIncidentStatus::Pending;
    }

    public function isResolved(): bool
    {
        return $this->status === AccountClosureIncidentStatus::Resolved;
    }

    /**
     * O que pede a atenção de alguém no Backoffice: os pendentes e os resolvidos por confirmar.
     *
     * @param  Builder<AccountClosureIncident>  $query
     * @return Builder<AccountClosureIncident>
     */
    public function scopeNeedingAttention(Builder $query): Builder
    {
        return $query->whereIn('status', [AccountClosureIncidentStatus::Pending->value, AccountClosureIncidentStatus::Resolved->value]);
    }

    /**
     * @param  Builder<AccountClosureIncident>  $query
     * @return Builder<AccountClosureIncident>
     */
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', AccountClosureIncidentStatus::Pending->value);
    }
}
