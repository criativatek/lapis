<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Uma pessoa bloqueou outra (docs/colaboracao-entre-contas-pessoais.md, secções 2 e 8): os
 * convites dessa pessoa deixam de lhe aparecer e não se cria relação nova entre as duas. É
 * imediato e silencioso — quem foi bloqueado não o sabe.
 *
 * @property int $id
 * @property string $ulid
 * @property int $blocker_id
 * @property int $blocked_id
 */
class CollaborationBlock extends Model
{
    use HasUlids;

    protected $fillable = ['blocker_id', 'blocked_id'];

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

    /**
     * @return BelongsTo<User, $this>
     */
    public function blocked(): BelongsTo
    {
        return $this->belongsTo(User::class, 'blocked_id');
    }

    /** Alguma das duas pessoas bloqueou a outra? */
    public static function between(int $a, int $b): bool
    {
        return self::query()
            ->where(fn ($q) => $q->where('blocker_id', $a)->where('blocked_id', $b))
            ->orWhere(fn ($q) => $q->where('blocker_id', $b)->where('blocked_id', $a))
            ->exists();
    }
}
