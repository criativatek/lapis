<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * O registo de uma reassociação dos elementos de avaliação de uma turma aos
 * domínios do perfil em vigor (decisão 9.6). `allocations_before` e
 * `allocations_after` guardam o estado exato das alocações tocadas, por
 * pergunta; `impact_preview` é o impacto nas propostas mostrado e confirmado.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $class_id
 * @property int $profile_version_id
 * @property array<int|string, int|null> $mapping
 * @property list<array<string, mixed>> $allocations_before
 * @property list<array<string, mixed>> $allocations_after
 * @property array<string, mixed> $impact_preview
 * @property int $affected_enrollment_count
 * @property int $recalculated_result_count
 * @property string $reason
 * @property int $confirmed_by Quem de facto confirmou (em acesso técnico, o administrador).
 * @property int|null $on_behalf_of_user_id O professor representado em acesso técnico.
 * @property Carbon $confirmed_at
 */
#[Fillable([
    'class_id', 'profile_version_id', 'mapping', 'allocations_before', 'allocations_after', 'impact_preview',
    'affected_enrollment_count', 'recalculated_result_count', 'reason',
    'confirmed_by', 'on_behalf_of_user_id', 'confirmed_at',
])]
class ClassDomainReassociation extends Model
{
    use BelongsToOrganization, HasUlids;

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
            'mapping' => 'array',
            'allocations_before' => 'array',
            'allocations_after' => 'array',
            'impact_preview' => 'array',
            'confirmed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<SchoolClass, $this>
     */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }
}
