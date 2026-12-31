<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Um pedido de acesso a uma área experimental. SEM TEXTO LIVRE: quem pediu, que área, o estado e
 * quem decidiu — nunca dados de alunos. Nunca se apaga; muda só de estado, uma vez, de pendente para
 * aprovado, recusado, encerrado sem decisão ou retirado pelo próprio professor. Os campos escrevem-se
 * só pelas ações (`forceFill`).
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int|null $user_id
 * @property string $module_key
 * @property ExperimentalAccessRequestStatus $status
 * @property string|null $pending_module_key
 * @property int|null $acceptance_id
 * @property int|null $capability_grant_id
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property Carbon|null $decline_lifted_at quando a plataforma levantou a recusa (só num recusado)
 * @property int|null $decline_lifted_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class ExperimentalAccessRequest extends Model
{
    use BelongsToOrganization, HasUlids;

    protected static function booted(): void
    {
        static::updating(function (self $request): void {
            if ($request->getOriginal('status') !== ExperimentalAccessRequestStatus::Pending && ! self::isDeclineLift($request)) {
                throw new LogicException('Um pedido já decidido não se altera.');
            }
        });
        static::deleting(fn (): never => throw new LogicException('Os pedidos de acesso não se apagam.'));
    }

    /**
     * A única mudança num pedido já decidido: levantar UMA vez a recusa de um pedido recusado
     * (`decline_lifted_at` e `decline_lifted_by`). O estado, quem fechou o pedido e quando ficam como estavam.
     */
    private static function isDeclineLift(self $request): bool
    {
        return $request->getOriginal('status') === ExperimentalAccessRequestStatus::Declined
            && $request->getOriginal('decline_lifted_at') === null
            && array_diff(array_keys($request->getDirty()), ['decline_lifted_at', 'decline_lifted_by', 'updated_at']) === [];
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
            'status' => ExperimentalAccessRequestStatus::class,
            'decided_at' => 'datetime',
            'decline_lifted_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** @return BelongsTo<User, $this> */
    public function declineLifter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decline_lifted_by');
    }

    /** @return BelongsTo<CapabilityGrant, $this> */
    public function capabilityGrant(): BelongsTo
    {
        return $this->belongsTo(CapabilityGrant::class);
    }
}
