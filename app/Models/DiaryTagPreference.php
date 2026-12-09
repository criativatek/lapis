<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Favorita ou escondida: a preferência de UMA pessoa, numa organização, sobre uma etiqueta do
 * diário — do sistema (que não se edita) ou sua. Configuração pessoal: nunca se transfere e
 * sai com a conta.
 *
 * Nenhum campo é atribuível em massa: DiaryTagController define tudo com `forceFill`.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $user_id
 * @property int $diary_tag_id
 * @property bool $favourite
 * @property bool $hidden
 */
class DiaryTagPreference extends Model
{
    use BelongsToOrganization;

    protected function casts(): array
    {
        return [
            'favourite' => 'boolean',
            'hidden' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<DiaryTag, $this>
     */
    public function tag(): BelongsTo
    {
        return $this->belongsTo(DiaryTag::class, 'diary_tag_id');
    }
}
