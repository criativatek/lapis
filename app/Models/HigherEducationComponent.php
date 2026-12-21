<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['regime_id', 'label', 'position', 'weight', 'minimum_value', 'minimum_base', 'max_score', 'allows_portfolio'])]
class HigherEducationComponent extends Model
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
        return ['weight' => 'decimal:2', 'minimum_value' => 'decimal:2', 'minimum_base' => 'decimal:2', 'max_score' => 'decimal:2', 'allows_portfolio' => 'boolean'];
    }

    public function regime(): BelongsTo
    {
        return $this->belongsTo(HigherEducationRegime::class);
    }

    public function scores(): HasMany
    {
        return $this->hasMany(HigherEducationComponentScore::class, 'component_id');
    }
}
