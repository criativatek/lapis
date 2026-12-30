<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * De onde veio a estrutura de um elemento de avaliação copiado de uma partilha
 * (docs/partilha-de-materiais-entre-contas.md). Da organização de QUEM COPIOU, ligada ao elemento
 * copiado; o original nunca é referido. Só ids, a versão e o hash da fotografia copiada.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $instrument_id
 * @property InstrumentOriginType $origin_type
 * @property int $origin_id
 * @property int|null $snapshot_version
 * @property string|null $snapshot_hash
 * @property Carbon|null $created_at
 */
class InstrumentOrigin extends Model
{
    use BelongsToOrganization;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'origin_type' => InstrumentOriginType::class,
            'snapshot_version' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Instrument, $this>
     */
    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class);
    }
}
