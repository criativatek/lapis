<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Uma exceção ao previsto na aplicação de uma adaptação, num elemento de avaliação
 * (docs/domain-model.md §10.1). Texto sobre uma criança (`note`, cifrada): nunca entra em
 * cálculo, documentos da turma, pesquisa, emails, auditoria nem contexto de IA. Escreve-a e
 * lê-a AdaptationExceptions, e mais ninguém.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $instrument_id
 * @property int $enrollment_id
 * @property int $intervention_id
 * @property string $adaptation_code
 * @property AdaptationExceptionOutcome $outcome
 * @property string|null $note
 * @property int $lock_version
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['instrument_id', 'enrollment_id', 'intervention_id', 'adaptation_code', 'outcome', 'note', 'lock_version', 'created_by', 'updated_by'])]
class AssessmentAdaptationException extends Model
{
    use BelongsToOrganization, HasUlids;

    public const int NOTE_MAX_LENGTH = 300;

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    protected function casts(): array
    {
        return [
            'outcome' => AdaptationExceptionOutcome::class,
            'note' => 'encrypted',
            'lock_version' => 'integer',
        ];
    }

    /**
     * Pode este código ser o de uma adaptação? Os do processo de avaliação e as duas adaptações
     * curriculares — os mesmos que a leitura do elemento conhece.
     */
    public static function isAdaptationCode(string $code): bool
    {
        return EvaluationAdaptationCode::tryFrom($code) !== null
            || in_array($code, [SupportMeasureCode::NonSignificantCurricularAdaptation->value, SupportMeasureCode::SignificantCurricularAdaptation->value], true);
    }

    /**
     * @return BelongsTo<Instrument, $this>
     */
    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class);
    }

    /**
     * @return BelongsTo<Enrollment, $this>
     */
    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }

    /**
     * @return BelongsTo<Intervention, $this>
     */
    public function intervention(): BelongsTo
    {
        return $this->belongsTo(Intervention::class);
    }
}
