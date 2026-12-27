<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A classificação de um aluno numa prova. Vazio não é zero: sem classificação
 * a linha não existe, ou existe com um estado (falta, trabalho alternativo).
 *
 * @property int $id
 * @property int $organization_id
 * @property int $component_id
 * @property int $enrollment_id
 * @property numeric-string|null $score
 * @property string $status
 * @property numeric-string|null $raw_points A fração exata quando veio de uma grelha.
 * @property numeric-string|null $raw_max
 * @property numeric-string|null $portfolio_points
 * @property int|null $recorded_by
 * @property-read HigherEducationComponent $component
 * @property-read Enrollment $enrollment
 */
#[Fillable(['component_id', 'enrollment_id', 'score', 'status', 'portfolio_points', 'recorded_by', 'raw_points', 'raw_max'])]
class HigherEducationComponentScore extends Model
{
    use BelongsToOrganization;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['score' => 'decimal:2', 'portfolio_points' => 'decimal:2', 'raw_points' => 'decimal:2', 'raw_max' => 'decimal:2'];
    }

    /** @return BelongsTo<HigherEducationComponent, $this> */
    public function component(): BelongsTo
    {
        return $this->belongsTo(HigherEducationComponent::class);
    }

    /** @return BelongsTo<Enrollment, $this> */
    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }
}
