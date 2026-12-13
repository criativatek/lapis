<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A relação de colaboração entre DUAS PESSOAS com contas pessoais
 * (docs/colaboracao-entre-contas-pessoais.md, secção 2): nasce de um convite aceite, dá a cada
 * uma o direito de receber pedidos da outra, e termina por qualquer das duas, sem motivo.
 * Nenhuma instituição é parte.
 *
 * O par guarda-se ordenado (`user_one_id` < `user_two_id`); `active_key` («um:dois») só
 * enquanto vigora — o índice único garante uma relação em vigor por par.
 *
 * @property int $id
 * @property string $ulid
 * @property int $user_one_id
 * @property int $user_two_id
 * @property string|null $active_key
 * @property int|null $invitation_id
 * @property Carbon $started_at
 * @property Carbon|null $ended_at
 * @property int|null $ended_by
 */
class CollaborationRelationship extends Model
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

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public static function keyFor(int $a, int $b): string
    {
        return min($a, $b).':'.max($a, $b);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function userOne(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_one_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function userTwo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_two_id');
    }

    public function isActive(): bool
    {
        return $this->ended_at === null;
    }

    public function involves(User $user): bool
    {
        return in_array((int) $user->getKey(), [(int) $this->user_one_id, (int) $this->user_two_id], true);
    }

    public function otherId(User $user): int
    {
        return (int) $this->user_one_id === (int) $user->getKey() ? (int) $this->user_two_id : (int) $this->user_one_id;
    }

    public function other(User $user): User
    {
        return (int) $this->user_one_id === (int) $user->getKey() ? $this->userTwo : $this->userOne;
    }

    /**
     * @param  Builder<CollaborationRelationship>  $query
     * @return Builder<CollaborationRelationship>
     */
    public function scopeOf(Builder $query, User $user): Builder
    {
        return $query->where(fn (Builder $inner) => $inner->where('user_one_id', $user->getKey())->orWhere('user_two_id', $user->getKey()));
    }

    /**
     * @param  Builder<CollaborationRelationship>  $query
     * @return Builder<CollaborationRelationship>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('ended_at');
    }

    public static function activeBetween(int $a, int $b): ?self
    {
        return self::query()->where('active_key', self::keyFor($a, $b))->first();
    }
}
