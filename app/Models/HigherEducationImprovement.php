<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['class_id', 'enrollment_id', 'value', 'justification', 'recorded_by'])]
class HigherEducationImprovement extends Model
{
    use BelongsToOrganization;

    protected function casts(): array
    {
        return ['value' => 'decimal:2'];
    }
}
