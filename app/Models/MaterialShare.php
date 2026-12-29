<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A partilha NOMEADA de um material com um colega da mesma organização (docs/domain-model.md,
 * «Partilha de materiais»).
 *
 * SÓ A ESTRUTURA, NA VERSÃO ATUAL. Enquanto a partilha valer, o destinatário vê a estrutura atual
 * do elemento na importação de elementos e copia-a para uma turma sua quando quiser; nunca lê
 * alunos, pontuações, comentários, observações nem resultados. A partilha deixa de valer quando é
 * retirada (`revoked_at`) ou quando quem a fez perde a autoridade sobre a turma — e então fica
 * retirada de vez (InstrumentSharing::revokeForLostClass, withLiveAuthority); as cópias já feitas
 * são de quem as fez e ficam.
 *
 * Nenhum campo é atribuível em massa: InstrumentSharing define tudo com `forceFill`.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property SharedMaterialType $material_type
 * @property int $material_id
 * @property int $shared_by
 * @property int $shared_with
 * @property Carbon|null $revoked_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class MaterialShare extends Model
{
    use BelongsToOrganization;
    use HasUlids;

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    protected function casts(): array
    {
        return [
            'material_type' => SharedMaterialType::class,
            'revoked_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null;
    }

    /**
     * O elemento partilhado. Só tem sentido com `material_type = instrument`; quem o lê filtra
     * primeiro por tipo (scopeOfInstruments). Um elemento apagado não se carrega (SoftDeletes).
     *
     * @return BelongsTo<Instrument, $this>
     */
    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class, 'material_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function sharedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'shared_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function sharedWith(): BelongsTo
    {
        return $this->belongsTo(User::class, 'shared_with');
    }

    /**
     * @param  Builder<MaterialShare>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull($query->qualifyColumn('revoked_at'));
    }

    /**
     * @param  Builder<MaterialShare>  $query
     */
    public function scopeOfInstruments(Builder $query): void
    {
        $query->where($query->qualifyColumn('material_type'), SharedMaterialType::Instrument->value);
    }
}
