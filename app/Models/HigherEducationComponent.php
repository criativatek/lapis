<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Uma prova (componente) do regime de avaliação de uma unidade curricular.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $regime_id
 * @property string $label
 * @property int $position
 * @property numeric-string $weight
 * @property numeric-string|null $minimum_value
 * @property numeric-string $minimum_base
 * @property numeric-string $max_score
 * @property bool $allows_portfolio
 * @property-read HigherEducationRegime $regime
 * @property-read Collection<int, HigherEducationComponentScore> $scores
 */
#[Fillable(['regime_id', 'label', 'position', 'weight', 'minimum_value', 'minimum_base', 'max_score', 'allows_portfolio'])]
class HigherEducationComponent extends Model
{
    use BelongsToOrganization, HasUlids;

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
        return [
            'weight' => 'decimal:2',
            'minimum_value' => 'decimal:2',
            'minimum_base' => 'decimal:2',
            'max_score' => 'decimal:2',
            'allows_portfolio' => 'boolean',
        ];
    }

    /** @return BelongsTo<HigherEducationRegime, $this> */
    public function regime(): BelongsTo
    {
        return $this->belongsTo(HigherEducationRegime::class);
    }

    /** @return HasMany<HigherEducationComponentScore, $this> */
    public function scores(): HasMany
    {
        return $this->hasMany(HigherEducationComponentScore::class, 'component_id');
    }
}
