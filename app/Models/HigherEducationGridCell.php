<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * O que está numa célula da grelha. Vazio não é zero: «pending» é por corrigir, «blank» é uma
 * resposta em branco (vale zero), «scored» tem pontuação (que pode ser zero) e «not_applicable»
 * sai da cotação aplicável.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $grid_id
 * @property int $item_id
 * @property int $enrollment_id
 * @property string $state
 * @property numeric-string|null $points
 * @property int $version
 * @property int|null $updated_by
 */
#[Fillable(['grid_id', 'item_id', 'enrollment_id', 'state', 'points', 'version', 'updated_by'])]
class HigherEducationGridCell extends Model
{
    use BelongsToOrganization;

    public const STATE_PENDING = 'pending';

    public const STATE_SCORED = 'scored';

    public const STATE_BLANK = 'blank';

    public const STATE_NOT_APPLICABLE = 'not_applicable';

    public const STATES = [self::STATE_PENDING, self::STATE_SCORED, self::STATE_BLANK, self::STATE_NOT_APPLICABLE];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['points' => 'decimal:2', 'version' => 'integer'];
    }
}
