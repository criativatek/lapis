<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Support\HigherEducation\InstitutionKey;
use Database\Factories\AcademicYearFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A school year — the calculation boundary. No calculation crosses it; prior-year
 * data is never mixed into the current year (§9.1, domain-model.md §2.2).
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property string $label
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 * @property AcademicYearStatus $status
 * @property string $country_code
 * @property string|null $region_code
 * @property EducationLevel $education_level
 * @property string|null $institution_name
 * @property string $institution_key
 * @property Carbon|null $closed_at
 * @property int|null $closed_by
 */
#[Fillable(['label', 'starts_on', 'ends_on', 'status', 'country_code', 'region_code', 'education_level', 'institution_name'])]
class AcademicYear extends Model
{
    /** @use HasFactory<AcademicYearFactory> */
    use BelongsToOrganization, HasFactory, HasUlids;

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    /**
     * `institution_key` é derivada: acompanha SEMPRE o nome da instituição. Calcula-se ao criar e
     * recalcula-se quando o nome (ou o nível) muda; nunca se escreve à mão. Nos anos da escola é ''.
     * A unicidade (nível, chave, designação) é validada nos pedidos (422) e imposta pelo índice.
     */
    protected static function booted(): void
    {
        static::saving(function (AcademicYear $year): void {
            if (! $year->exists || $year->isDirty(['institution_name', 'education_level'])) {
                $year->institution_key = InstitutionKey::forYear($year->education_level ?? EducationLevel::School, $year->institution_name);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'status' => AcademicYearStatus::class,
            'education_level' => EducationLevel::class,
            'closed_at' => 'datetime',
        ];
    }

    /**
     * O ano letivo da organização cujo intervalo contém a data (`Y-m-d`).
     * Se mais de um a contiver (anos que se tocam), o de `starts_on` mais
     * recente; `null` se nenhum. `whereDate` dos dois lados: são colunas
     * `date` e comparadas como texto perderiam o dia-limite.
     */
    public static function containing(string $date): ?self
    {
        return static::query()
            ->forSchool()
            ->whereDate('starts_on', '<=', $date)
            ->whereDate('ends_on', '>=', $date)
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Só os anos do básico e secundário. O ensino superior vive à parte (`/superior`):
     * qualquer ecrã ou cálculo do contexto da escola parte daqui.
     *
     * @param  Builder<AcademicYear>  $query
     * @return Builder<AcademicYear>
     */
    public function scopeForSchool(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('education_level'), EducationLevel::School);
    }

    /**
     * Só os anos do ensino superior (a área `/superior`).
     *
     * @param  Builder<AcademicYear>  $query
     * @return Builder<AcademicYear>
     */
    public function scopeForHigherEducation(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('education_level'), EducationLevel::Higher);
    }

    public function isHigherEducation(): bool
    {
        return $this->education_level === EducationLevel::Higher;
    }

    /**
     * @return HasMany<AcademicPeriod, $this>
     */
    public function periods(): HasMany
    {
        return $this->hasMany(AcademicPeriod::class)->orderBy('sequence');
    }

    /** @return HasMany<SchoolClass, $this> */
    public function classes(): HasMany
    {
        return $this->hasMany(SchoolClass::class);
    }

    /**
     * As exceções letivas deste ano — feriados, interrupções e dias não letivos
     * (Fase 5.4). Estrutura do ano tal como os períodos acima, e editada no
     * mesmo formulário; a diferença é que não têm ordem nenhuma para respeitar,
     * pelo que se leem pela data, que é como se leem num calendário.
     *
     * @return HasMany<AcademicCalendarException, $this>
     */
    public function exceptions(): HasMany
    {
        return $this->hasMany(AcademicCalendarException::class)
            ->orderBy('starts_on')
            ->orderBy('title');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function isEditable(): bool
    {
        return $this->status->isEditable();
    }
}
