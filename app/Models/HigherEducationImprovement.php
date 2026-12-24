<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A melhoria de nota de um aluno, sempre com justificação.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $class_id
 * @property int $enrollment_id
 * @property numeric-string $value
 * @property string $justification
 * @property int|null $recorded_by
 */
#[Fillable(['class_id', 'enrollment_id', 'value', 'justification', 'recorded_by'])]
class HigherEducationImprovement extends Model
{
    use BelongsToOrganization;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'value' => 'decimal:2',
            // Texto livre sobre um estudante: cifrado em repouso, como o do histórico e o resto da aplicação.
            'justification' => 'encrypted',
        ];
    }
}
