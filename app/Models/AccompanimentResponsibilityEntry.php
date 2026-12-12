<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * UMA responsabilidade de um acompanhamento (docs/domain-model.md §10.11): o
 * acompanhamento tem uma LISTA de responsabilidades, uma linha por cada uma, nunca
 * repetida. A linha é parte do acompanhamento — não tem organização própria nem se lê
 * sozinha: chega-se a ela SEMPRE pelo acompanhamento (que é do tenant), e escreve-se só por
 * `Accompaniment::syncResponsibilities()`.
 *
 * @property int $id
 * @property int $accompaniment_id
 * @property AccompanimentResponsibility $responsibility
 */
#[Fillable(['responsibility'])]
class AccompanimentResponsibilityEntry extends Model
{
    protected $table = 'accompaniment_responsibilities';

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'responsibility' => AccompanimentResponsibility::class,
        ];
    }

    /**
     * @return BelongsTo<Accompaniment, $this>
     */
    public function accompaniment(): BelongsTo
    {
        return $this->belongsTo(Accompaniment::class);
    }
}
