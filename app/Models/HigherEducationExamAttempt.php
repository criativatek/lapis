<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['class_id', 'enrollment_id', 'season', 'taken_on', 'score', 'status', 'recorded_by'])]
class HigherEducationExamAttempt extends Model
{
    use BelongsToOrganization, HasUlids;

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
        return ['taken_on' => 'date', 'score' => 'decimal:2'];
    }
}
