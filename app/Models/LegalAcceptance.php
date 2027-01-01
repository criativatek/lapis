<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Uma aceitação das condições de utilização, na caixa única (registo ou reconfirmação). Só se acrescenta.
 *
 * É DA CONTA, NÃO DE UMA ORGANIZAÇÃO: não tem o âmbito do inquilino. A organização fica só como contexto (onde a
 * pessoa estava e em que qualidade), nunca como dona do registo. Não guarda IP nem navegador.
 *
 * @property int $id
 * @property string $ulid
 * @property int $user_id
 * @property int|null $organization_id
 * @property string|null $organization_type
 * @property string|null $organization_role
 * @property string $context
 * @property string $terms_version
 * @property string $processing_version
 * @property string $privacy_version
 * @property string $declaration_version
 * @property string $text_hash
 * @property Carbon $accepted_at
 * @property-read LegalAcceptanceText|null $text
 */
#[Fillable(['user_id', 'organization_id', 'organization_type', 'organization_role', 'context', 'terms_version', 'processing_version', 'privacy_version', 'declaration_version', 'text_hash', 'accepted_at'])]
class LegalAcceptance extends Model
{
    use HasUlids;

    public const CONTEXT_REGISTRATION = 'registration';

    public const CONTEXT_RECONFIRMATION = 'reconfirmation';

    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('O registo das aceitações não se altera.'));
        static::deleting(fn (): never => throw new LogicException('O registo das aceitações não se apaga.'));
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
        return ['accepted_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<LegalAcceptanceText, $this> */
    public function text(): BelongsTo
    {
        return $this->belongsTo(LegalAcceptanceText::class, 'text_hash', 'text_hash');
    }
}
