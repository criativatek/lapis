<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * O RASTO de um registo de aluno absorvido noutro (docs/domain-model.md §10.25).
 *
 * O registo absorvido já não existe; ficam o seu ulid e pseudónimo (para um backup antigo ou
 * uma ligação antiga encontrarem o aluno que ficou), o manifesto do que mudou (tabela → ids,
 * sem conteúdo) e os valores de identidade descartados, cifrados, para o suporte poder reverter.
 *
 * Só se escreve por MergeStudents e nunca se apaga.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $kept_student_id
 * @property string $absorbed_student_ulid
 * @property string $absorbed_pseudonym_code
 * @property int|null $merged_by
 * @property Carbon $merged_at
 * @property array<string, mixed> $manifest
 * @property array<string, mixed>|null $discarded_identity
 */
class StudentMerge extends Model
{
    use BelongsToOrganization;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'merged_at' => 'datetime',
            'manifest' => 'array',
            'discarded_identity' => 'encrypted:array',
        ];
    }

    /**
     * @return BelongsTo<Student, $this>
     */
    public function keptStudent(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'kept_student_id');
    }
}
