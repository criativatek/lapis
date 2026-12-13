<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * As preferências de uma pessoa na colaboração direta entre contas pessoais: receber avisos
 * por email e receber convites. Sem linha, valem os valores por omissão (ambos ligados).
 *
 * @property int $id
 * @property int $user_id
 * @property bool $email_notices
 * @property bool $accepts_invitations
 */
class PersonalCollaborationSetting extends Model
{
    protected $fillable = ['user_id', 'email_notices', 'accepts_invitations'];

    protected function casts(): array
    {
        return [
            'email_notices' => 'boolean',
            'accepts_invitations' => 'boolean',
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
}
