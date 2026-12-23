<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Database\Factories\SubjectFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A discipline (Português, Matemática, …).
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property string $name
 * @property string $code
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'code'])]
class Subject extends Model
{
    /** @use HasFactory<SubjectFactory> */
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
     * As disciplinas que a escola pode escolher e listar: exclui as usadas SÓ por turmas de anos do
     * ensino superior (as unidades curriculares). Uma disciplina sem turmas, ou partilhada com a
     * escola, continua a aparecer.
     *
     * @param  Builder<Subject>  $query
     * @return Builder<Subject>
     */
    public function scopeForSchool(Builder $query): Builder
    {
        return $query->where(fn (Builder $subjects) => $subjects
            ->whereNotIn($query->qualifyColumn('id'), SchoolClass::query()->select('classes.subject_id'))
            ->orWhereIn($query->qualifyColumn('id'), SchoolClass::query()->inSchool()->select('classes.subject_id')));
    }
}
