<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A grelha de correção por questões de uma prova do regime (`component_id`) ou de uma época de
 * exame (`season`) de uma unidade curricular. Alimenta a classificação só quando o docente confirma.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $class_id
 * @property int|null $component_id
 * @property string|null $season
 * @property Carbon|null $applied_on
 * @property int $revision
 * @property Carbon|null $confirmed_at
 * @property int|null $confirmed_by
 * @property-read SchoolClass $schoolClass
 * @property-read HigherEducationComponent|null $component
 * @property-read Collection<int, HigherEducationGridItem> $items
 */
#[Fillable(['class_id', 'component_id', 'season', 'applied_on', 'revision', 'confirmed_at', 'confirmed_by'])]
class HigherEducationGrid extends Model
{
    use BelongsToOrganization, HasUlids;

    public const SEASONS = ['normal', 'appeal', 'special'];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    public function isExam(): bool
    {
        return $this->season !== null;
    }

    /** A designação da prova, tal como está no regime (ou a época do exame): não se pede outra vez. */
    public function title(): string
    {
        return match ($this->season) {
            'normal' => __('Exame — época normal'),
            'appeal' => __('Exame — recurso'),
            'special' => __('Exame — época especial'),
            default => $this->component === null ? __('Prova') : $this->component->label,
        };
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['applied_on' => 'date', 'revision' => 'integer', 'confirmed_at' => 'datetime'];
    }

    /** @return BelongsTo<SchoolClass, $this> */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }

    /** @return BelongsTo<HigherEducationComponent, $this> */
    public function component(): BelongsTo
    {
        return $this->belongsTo(HigherEducationComponent::class, 'component_id');
    }

    /** @return HasMany<HigherEducationGridItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(HigherEducationGridItem::class, 'grid_id')->orderBy('position');
    }

    /** @return HasMany<HigherEducationGridCell, $this> */
    public function cells(): HasMany
    {
        return $this->hasMany(HigherEducationGridCell::class, 'grid_id');
    }

    /** @return HasMany<HigherEducationGridStudent, $this> */
    public function students(): HasMany
    {
        return $this->hasMany(HigherEducationGridStudent::class, 'grid_id');
    }
}
