<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['component_id', 'enrollment_id', 'score', 'status', 'portfolio_points', 'recorded_by'])]
class HigherEducationComponentScore extends Model
{
    use BelongsToOrganization;

    protected function casts(): array
    {
        return ['score' => 'decimal:2', 'portfolio_points' => 'decimal:2'];
    }

    public function component(): BelongsTo
    {
        return $this->belongsTo(HigherEducationComponent::class);
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }
}
