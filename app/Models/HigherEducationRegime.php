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
 * O regime de avaliação de uma unidade curricular do ensino superior.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $class_id
 * @property numeric-string $global_minimum
 * @property numeric-string $improvement_max
 * @property numeric-string $exam_minimum
 * @property numeric-string $exam_max_score
 * @property numeric-string|null $portfolio_cap
 * @property list<string>|null $criteria
 * @property int $revision
 * @property-read SchoolClass $schoolClass
 * @property-read Collection<int, HigherEducationComponent> $components
 */
#[Fillable(['class_id', 'global_minimum', 'improvement_max', 'exam_minimum', 'exam_max_score', 'portfolio_cap', 'criteria', 'revision'])]
class HigherEducationRegime extends Model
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
            'criteria' => 'array',
            'revision' => 'integer',
            'global_minimum' => 'decimal:2',
            'improvement_max' => 'decimal:2',
            'exam_minimum' => 'decimal:2',
            'exam_max_score' => 'decimal:2',
            'portfolio_cap' => 'decimal:2',
        ];
    }

    /**
     * Bloqueia (FOR UPDATE) o regime da unidade, se existir, pela chave primária: o id lê-se primeiro sem
     * bloqueio, para que uma unidade ainda sem regime não deixe um bloqueio de intervalo (gap lock) no
     * índice de `class_id`, que prenderia um `saveRegime` concorrente. Corre dentro da transação de quem
     * chama, antes do bloqueio da turma (a ordem é sempre regime → turma).
     */
    public static function lockForClassIfPresent(SchoolClass $class): void
    {
        $regimeId = self::query()->where('class_id', $class->getKey())->value('id');

        if ($regimeId !== null) {
            self::query()->whereKey($regimeId)->lockForUpdate()->first();
        }
    }

    /** @return BelongsTo<SchoolClass, $this> */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }

    /** @return HasMany<HigherEducationComponent, $this> */
    public function components(): HasMany
    {
        return $this->hasMany(HigherEducationComponent::class, 'regime_id')->orderBy('position');
    }
}
