<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A ADVERTÊNCIA (G2) E O FACTO QUE A MOTIVOU (desenho técnico da advertência, §1.3). Só ids e o
 * autor — nenhum texto, nenhum nome. Uma advertência liga-se a vários factos; um facto a uma
 * advertência no máximo. Escreve-se só pelo LinkWarningToFacts (e pelo registo de um facto com
 * «Aplicar advertência»), nunca por proximidade de datas e nunca por um alerta.
 *
 * Apaga-se FISICAMENTE quando um dos dois registos é eliminado (EvidenceRecord::deleting) ou
 * quando o professor retira o facto. Nunca ressuscita.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $consequence_record_id
 * @property int $fact_record_id
 * @property int $created_by
 */
#[Fillable(['consequence_record_id', 'fact_record_id', 'created_by'])]
class EvidenceRecordConsequence extends Model
{
    use BelongsToOrganization;

    /**
     * @return BelongsTo<EvidenceRecord, $this>
     */
    public function consequence(): BelongsTo
    {
        return $this->belongsTo(EvidenceRecord::class, 'consequence_record_id');
    }

    /**
     * @return BelongsTo<EvidenceRecord, $this>
     */
    public function fact(): BelongsTo
    {
        return $this->belongsTo(EvidenceRecord::class, 'fact_record_id');
    }

    /**
     * Só as ligações cujos DOIS registos estão vivos (defesa em profundidade): o `deleting` do
     * EvidenceRecord já as apaga, mas uma eliminação em massa pelo construtor de consultas não
     * dispara eventos — nenhuma leitura deve confiar só nele.
     *
     * @param  Builder<EvidenceRecordConsequence>  $query
     * @return Builder<EvidenceRecordConsequence>
     */
    public function scopeLive(Builder $query): Builder
    {
        $live = EvidenceRecord::query()->select('id');

        return $query->whereIn('consequence_record_id', $live)->whereIn('fact_record_id', (clone $live));
    }
}
