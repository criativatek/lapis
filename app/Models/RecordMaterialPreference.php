<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A personalização do catálogo de materiais por professor, dentro de uma organização (Fase 1,
 * desenho §3.1): ocultar um material do catálogo, mudar a ordem ou acrescentar um material seu
 * (`custom:<ulid>`, com `label`). Sem linhas aplica-se o catálogo por omissão; ocultar nunca
 * apaga registos antigos.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $user_id
 * @property string $material_key
 * @property string|null $label
 * @property bool $hidden
 * @property int $position
 */
#[Fillable(['user_id', 'material_key', 'label', 'hidden', 'position'])]
class RecordMaterialPreference extends Model
{
    use BelongsToOrganization;

    protected function casts(): array
    {
        return [
            'hidden' => 'boolean',
            'position' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
