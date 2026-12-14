<?php

namespace App\Models;

use App\Support\Collaboration\ColleagueSearch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * As preferências de uma pessoa na colaboração direta entre contas pessoais: receber avisos
 * por email e receber convites. Sem linha, valem os valores por omissão (ambos ligados).
 *
 * E a autorização para ser encontrado pelo nome (DESLIGADA por omissão), com a informação
 * profissional que a pessoa quis mostrar. Fora do `$fillable`: só `SetColleagueDiscovery` as escreve.
 *
 * @property int $id
 * @property int $user_id
 * @property bool $email_notices
 * @property bool $accepts_invitations
 * @property bool $findable_by_name
 * @property string|null $professional_info
 * @property string|null $search_name O nome reduzido ao que se compara; só com a autorização ligada.
 */
class PersonalCollaborationSetting extends Model
{
    protected $fillable = ['user_id', 'email_notices', 'accepts_invitations'];

    protected function casts(): array
    {
        return [
            'email_notices' => 'boolean',
            'accepts_invitations' => 'boolean',
            'findable_by_name' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function emailNoticesFor(User $user): bool
    {
        return (bool) (self::query()->where('user_id', $user->getKey())->value('email_notices') ?? true);
    }

    public static function acceptsInvitations(User $user): bool
    {
        return (bool) (self::query()->where('user_id', $user->getKey())->value('accepts_invitations') ?? true);
    }

    /** O nome da conta mudou: a pesquisa acompanha-o, se a pessoa a autorizou. */
    public static function refreshSearchName(User $user): void
    {
        self::query()->where('user_id', $user->getKey())->where('findable_by_name', true)
            ->update(['search_name' => ColleagueSearch::searchName((string) $user->name)]);
    }
}
