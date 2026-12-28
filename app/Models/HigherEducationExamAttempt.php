<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Uma tentativa de exame (normal, recurso ou especial) de um aluno.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $class_id
 * @property int $enrollment_id
 * @property string $season
 * @property Carbon|null $taken_on
 * @property numeric-string|null $score
 * @property string $status
 * @property numeric-string|null $raw_points A fração exata quando veio de uma grelha.
 * @property numeric-string|null $raw_max
 * @property int|null $recorded_by
 */
#[Fillable(['class_id', 'enrollment_id', 'season', 'taken_on', 'score', 'status', 'recorded_by', 'raw_points', 'raw_max'])]
class HigherEducationExamAttempt extends Model
{
    use BelongsToOrganization, HasUlids;

    /** Registada por engano: fica guardada, mas não entra no cálculo nem na pauta, e pode repor-se. */
    public const STATUS_ANNULLED = 'annulled';

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['taken_on' => 'date', 'score' => 'decimal:2', 'raw_points' => 'decimal:2', 'raw_max' => 'decimal:2'];
    }
}
