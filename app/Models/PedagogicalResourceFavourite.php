<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Um recurso marcado como favorito por UMA pessoa, numa organização (E13, EE17) — um dos seus ou
 * um partilhado por um colega. Configuração pessoal: nunca se transfere e sai com a conta.
 *
 * Nenhum campo é atribuível em massa.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $user_id
 * @property int $pedagogical_resource_id
 */
class PedagogicalResourceFavourite extends Model
{
    use BelongsToOrganization;

    /**
     * @return BelongsTo<PedagogicalResource, $this>
     */
    public function resource(): BelongsTo
    {
        return $this->belongsTo(PedagogicalResource::class, 'pedagogical_resource_id');
    }
}
