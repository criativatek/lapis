<?php

namespace App\Models;

use Database\Factories\AiPersonalConnectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A ligação pessoal de um professor a um fornecedor de IA (ADR-0024).
 *
 * DA PESSOA, NUNCA DE UMA ORGANIZAÇÃO: não usa `BelongsToOrganization`, e quem a
 * lê filtra por `user_id` (`scopeOwnedBy`). A credencial é cifrada em repouso,
 * fica fora de `toArray()`/JSON e nunca vai para o navegador, para logs, para a
 * auditoria, para exportações ou para cópias de segurança.
 *
 * @property int $id
 * @property string $ulid
 * @property int $user_id
 * @property string $provider
 * @property string $status
 * @property string|null $credential
 * @property string|null $credential_fingerprint
 * @property string|null $credential_hint
 * @property string|null $provider_account_ref
 * @property string|null $default_model
 * @property bool $is_default_funding
 * @property int|null $personal_monthly_cap_micros
 * @property string $catalogue_version
 * @property Carbon $connected_at
 * @property Carbon|null $last_verified_at
 * @property Carbon|null $revoked_at
 * @property string|null $revoked_reason
 */
#[Fillable([
    'user_id', 'provider', 'status', 'credential', 'credential_fingerprint', 'credential_hint',
    'provider_account_ref', 'default_model', 'is_default_funding', 'personal_monthly_cap_micros',
    'catalogue_version', 'connected_at', 'last_verified_at', 'revoked_at', 'revoked_reason',
])]
#[Hidden(['credential'])]
class AiPersonalConnection extends Model
{
    /** @use HasFactory<AiPersonalConnectionFactory> */
    use HasFactory, HasUlids;

    public const PROVIDER_OPENROUTER = 'openrouter';

    /** Durante quanto tempo se mostra o caminho para apagar uma chave já desligada. */
    public const OLD_KEY_DAYS = 30;

    /** Pronta a usar. */
    public const ACTIVE = 'active';

    /** O fornecedor recusou a chave (401). */
    public const INVALID = 'invalid';

    /** Incidente: a resposta veio de um destino não aprovado. */
    public const SUSPENDED = 'suspended';

    /** Desligada pelo professor (ou substituída): sem credencial. */
    public const REVOKED = 'revoked';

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
            'credential' => 'encrypted',
            'is_default_funding' => 'boolean',
            'personal_monthly_cap_micros' => 'integer',
            'connected_at' => 'datetime',
            'last_verified_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @param  Builder<AiPersonalConnection>  $query
     * @return Builder<AiPersonalConnection>
     */
    public function scopeOwnedBy(Builder $query, User $user): Builder
    {
        return $query->where('user_id', $user->getKey());
    }

    /**
     * A ligação em vigor da pessoa: a mais recente que não foi desligada.
     */
    public static function currentFor(User $user): ?self
    {
        return self::query()->ownedBy($user)->where('status', '!=', self::REVOKED)->latest('id')->first();
    }

    public function isUsable(): bool
    {
        return $this->status === self::ACTIVE && $this->getRawOriginal('credential') !== null;
    }
}
