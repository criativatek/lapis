<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Uma fonte curricular oficial (um documento publicado, numa versão): de onde vêm as entradas do
 * sistema que apresentam uma referência oficial. Dados de referência, iguais em qualquer organização;
 * começa vazia e só se preenche a partir de um documento oficial registado (url + soma do ficheiro),
 * nunca de um texto escrito à mão. Uma versão nunca se sobrescreve: uma revisão é uma linha nova.
 *
 * @property int $id
 * @property string $ulid
 * @property string $title
 * @property string|null $publisher
 * @property string|null $subject_name
 * @property string|null $grade_level
 * @property string|null $version_label
 * @property Carbon|null $published_on
 * @property string|null $url
 * @property string|null $document_sha256
 * @property Carbon|null $imported_at
 * @property int|null $superseded_by_id
 */
#[Fillable([
    'title', 'publisher', 'subject_name', 'grade_level', 'version_label', 'published_on', 'url',
    'document_sha256', 'imported_at', 'superseded_by_id',
])]
class CurriculumSource extends Model
{
    use HasUlids;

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

    protected function casts(): array
    {
        return [
            'published_on' => 'date',
            'imported_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<CurriculumSource, $this>
     */
    public function supersededBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'superseded_by_id');
    }
}
