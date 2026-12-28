<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Uma questão de uma grelha do Ensino Superior, com a sua cotação.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $grid_id
 * @property int $position
 * @property string|null $group_label
 * @property string $label
 * @property numeric-string $max_points
 * @property string|null $criterion_note O critério de correção, escrito pelo docente.
 */
#[Fillable(['grid_id', 'position', 'group_label', 'label', 'max_points', 'criterion_note'])]
class HigherEducationGridItem extends Model
{
    use BelongsToOrganization, HasUlids;

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['max_points' => 'decimal:2', 'position' => 'integer'];
    }
}
