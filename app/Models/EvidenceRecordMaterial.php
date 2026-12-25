<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Um material de UMA situação (Fase 1, desenho §3): um registo de falta de material ou de
 * equipamento indisponível tem N linhas aqui. O `label` é o do momento do registo — o histórico
 * não muda quando o catálogo ou a lista do professor mudarem.
 *
 * Um registo eliminado (soft delete) mantém os seus materiais, mas nunca se contam: tudo o que
 * conta materiais parte de registos vivos.
 *
 * O `label` é CIFRADO em repouso (esquema 57, correção 3): num material `custom:` é texto escrito
 * pelo professor, ancorado num registo de um aluno (a regra da 0.309.0). Nunca se procura nem se
 * ordena pelo rótulo — só pela chave. A cópia leva-o em claro, como as outras colunas cifradas.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $evidence_record_id
 * @property string $material_key
 * @property string $label
 */
#[Fillable(['evidence_record_id', 'material_key', 'label'])]
class EvidenceRecordMaterial extends Model
{
    use BelongsToOrganization;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'label' => 'encrypted',
        ];
    }

    /**
     * @return BelongsTo<EvidenceRecord, $this>
     */
    public function record(): BelongsTo
    {
        return $this->belongsTo(EvidenceRecord::class, 'evidence_record_id')->withTrashed();
    }

    /**
     * Só os materiais de registos vivos: o ponto de partida de qualquer contagem por material.
     * Um registo eliminado (soft delete) guarda os seus, mas nunca contam.
     *
     * @param  Builder<EvidenceRecordMaterial>  $query
     * @return Builder<EvidenceRecordMaterial>
     */
    public function scopeOfLiveRecords(Builder $query): Builder
    {
        return $query->whereIn('evidence_record_id', EvidenceRecord::query()->select('id'));
    }
}
