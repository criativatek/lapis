<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['class_id', 'global_minimum', 'improvement_max', 'exam_minimum', 'exam_max_score', 'portfolio_cap', 'criteria'])]
class HigherEducationRegime extends Model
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
        return ['criteria' => 'array', 'global_minimum' => 'decimal:2', 'improvement_max' => 'decimal:2', 'exam_minimum' => 'decimal:2', 'exam_max_score' => 'decimal:2', 'portfolio_cap' => 'decimal:2'];
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }

    public function components(): HasMany
    {
        return $this->hasMany(HigherEducationComponent::class, 'regime_id')->orderBy('position');
    }
}
