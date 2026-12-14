<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

/**
 * «São alunos diferentes»: o par deixa de ser sugerido como possível duplicado. O par guarda-se
 * ordenado (`student_low_id` < `student_high_id`), por isso há uma só linha por par.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $student_low_id
 * @property int $student_high_id
 * @property int|null $created_by
 */
class StudentDistinction extends Model
{
    use BelongsToOrganization;

    protected $guarded = [];

    /**
     * @return array{int, int} o par ordenado
     */
    public static function orderedPair(int $a, int $b): array
    {
        return $a < $b ? [$a, $b] : [$b, $a];
    }
}
