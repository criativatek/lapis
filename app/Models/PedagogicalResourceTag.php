<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Uma etiqueta estruturada de um recurso (E13, EE17): a faceta (área, necessidade pedagógica,
 * competência, objetivo, livre) e o valor. Nunca um diagnóstico. É do recurso: sai com ele.
 *
 * Nenhum campo é atribuível em massa.
 *
 * @property int $id
 * @property int $pedagogical_resource_id
 * @property PedagogicalResourceFacet $facet
 * @property string $value
 */
class PedagogicalResourceTag extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'facet' => PedagogicalResourceFacet::class,
        ];
    }

    /**
     * @return BelongsTo<PedagogicalResource, $this>
     */
    public function resource(): BelongsTo
    {
        return $this->belongsTo(PedagogicalResource::class, 'pedagogical_resource_id');
    }
}
