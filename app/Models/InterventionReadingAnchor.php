<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A observação que fundamentou uma medida (E17, P2; docs/domain-model.md §10.1, «Âncora de leitura»):
 * de onde veio o resultado lido, quando, que domínio, com que critério se escolheram os alunos e,
 * só quando nada o congela, os valores dos alunos da medida.
 *
 * IMUTÁVEL. Nasce com a medida e nunca se reescreve: uma alteração posterior dos resultados não
 * muda o que se viu quando a estratégia foi decidida. Sem `updated_at`, e qualquer `update`
 * lança. (O encerramento de uma conta pessoal e o restauro escrevem pela base de dados, não por
 * este modelo.)
 *
 * NÃO É UMA MEDIDA DE EFICÁCIA, NEM UMA CAUSA, NEM UM RÓTULO. Descreve uma leitura. Sem texto livre.
 * Quem a escreve e quem a lê é `ReadingAnchors` (`BuildReadingAnchor`, `ReadingAnchorPresenter`).
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $intervention_id
 * @property ReadingAnchorSource $source_kind
 * @property int|null $assessment_moment_id
 * @property int|null $domain_id
 * @property ReadingAnchorCriterion $criterion
 * @property Carbon $read_on
 * @property array<string, mixed>|null $basis
 * @property list<array{enrollment_ulid: string, value: string|null, band_code: string|null, band_label: string|null}>|null $student_values
 * @property int|null $created_by
 * @property Carbon|null $created_at
 */
#[Fillable(['intervention_id', 'source_kind', 'assessment_moment_id', 'domain_id', 'criterion', 'read_on', 'basis', 'student_values', 'created_by', 'created_at'])]
class InterventionReadingAnchor extends Model
{
    use BelongsToOrganization, HasUlids;

    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('Uma âncora de leitura é imutável: o que se viu quando a estratégia foi decidida não se reescreve.');
        });
    }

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
            'source_kind' => ReadingAnchorSource::class,
            'criterion' => ReadingAnchorCriterion::class,
            'read_on' => 'date',
            'basis' => 'array',
            'student_values' => 'encrypted:array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Intervention, $this>
     */
    public function intervention(): BelongsTo
    {
        return $this->belongsTo(Intervention::class);
    }

    /**
     * @return BelongsTo<AssessmentMoment, $this>
     */
    public function assessmentMoment(): BelongsTo
    {
        return $this->belongsTo(AssessmentMoment::class);
    }

    /**
     * @return BelongsTo<Domain, $this>
     */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }
}
