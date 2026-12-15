<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Support\Hashing\CanonicalPayload;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * O cabeçalho de um momento histórico da avaliação.
 *
 * NÃO GUARDA RESULTADOS. Aponta para o conteúdo congelado que já existe — as
 * duas Pautas guardadas (leitura circunscrita ao período e leitura acumulada)
 * ou a fotografia de uma avaliação intercalar — e acrescenta o que esse
 * conteúdo não diz sozinho: o tipo de momento, a fundamentação (`basis`), a
 * versão e a autoria da confirmação.
 *
 * CONSOLIDAR NÃO FECHA NADA. A pauta viva, as classificações e os elementos
 * continuam editáveis (product-direction §3.4). Este registo só diz «isto foi
 * confirmado, assim, a esta data».
 *
 * IMUTÁVEL, COM DUAS EXCEÇÕES. Depois de criado, `status` só passa de `valid`
 * a `superseded` (com `superseded_at`) — é assim que uma retificação deixa a
 * versão anterior preservada e claramente substituída — ou de `valid` a
 * `annulled` (com `annulled_at`, `annulled_by` e `annulment_reason`), quando a
 * versão em vigor é anulada. Corrigir o conteúdo é criar uma versão nova a
 * seguir (RectifyAssessmentMoment); anular não apaga nem substitui nada
 * (AnnulAssessmentMoment). Sem `updated_at` e sem eliminação lógica.
 *
 * `confirmed_by` é nulo só num momento RESTAURADO de um backup cuja autoria
 * original não foi possível associar a uma conta desta instalação (nunca é
 * atribuída a quem importa); a interface diz «Autor original não identificado».
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $class_id
 * @property int|null $academic_period_id
 * @property AssessmentMomentKind $kind
 * @property string $label
 * @property Carbon $reference_date
 * @property Carbon $interval_starts_on
 * @property Carbon $interval_ends_on
 * @property AssessmentMomentOrigin $origin
 * @property int|null $period_sheet_id
 * @property int|null $accumulated_sheet_id
 * @property int|null $interim_assessment_id
 * @property int|null $assessment_profile_version_id
 * @property array<string, mixed> $basis
 * @property string $basis_hash
 * @property array<string, mixed>|null $synthesis
 * @property string|null $synthesis_hash
 * @property array<string, mixed>|null $statistics
 * @property string|null $statistics_hash
 * @property int $version
 * @property int|null $root_id
 * @property int|null $rectifies_id
 * @property string|null $rectification_reason
 * @property AssessmentMomentStatus $status
 * @property Carbon|null $superseded_at
 * @property Carbon|null $annulled_at
 * @property int|null $annulled_by
 * @property string|null $annulment_reason
 * @property int|null $confirmed_by
 * @property Carbon $confirmed_at
 */
#[Fillable([
    'class_id', 'academic_period_id', 'kind', 'label', 'reference_date', 'interval_starts_on',
    'interval_ends_on', 'origin', 'period_sheet_id', 'accumulated_sheet_id', 'interim_assessment_id',
    'assessment_profile_version_id', 'basis', 'basis_hash', 'synthesis', 'synthesis_hash', 'statistics', 'statistics_hash', 'version', 'root_id', 'rectifies_id',
    'rectification_reason', 'status', 'superseded_at', 'annulled_at', 'annulled_by', 'annulment_reason',
    'confirmed_by', 'confirmed_at',
])]
class AssessmentMoment extends Model
{
    use BelongsToOrganization, HasUlids;

    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(function (self $moment): void {
            $frozen = array_diff(array_keys($moment->getDirty()), [
                'status', 'superseded_at', 'annulled_at', 'annulled_by', 'annulment_reason',
            ]);

            if ($frozen !== []) {
                throw new LogicException(
                    'Um momento de consolidação é imutável e o seu conteúdo não se reescreve ('
                    .implode(', ', $frozen).'). Retifique-o para criar uma nova versão.',
                );
            }

            if ($moment->isDirty('status')
                && ($moment->getRawOriginal('status') !== AssessmentMomentStatus::Valid->value
                    || ! in_array($moment->status, [AssessmentMomentStatus::Superseded, AssessmentMomentStatus::Annulled], true))) {
                throw new LogicException('Um momento de consolidação só pode passar de válido a substituído ou a anulado.');
            }

            // Cada transição escreve exatamente as suas colunas.
            $touched = array_values(array_intersect(array_keys($moment->getDirty()), [
                'superseded_at', 'annulled_at', 'annulled_by', 'annulment_reason',
            ]));
            sort($touched);

            $expected = match ($moment->status) {
                AssessmentMomentStatus::Superseded => ['superseded_at'],
                AssessmentMomentStatus::Annulled => ['annulled_at', 'annulled_by', 'annulment_reason'],
                default => [],
            };

            if ($moment->isDirty('status') && $touched !== $expected) {
                throw new LogicException('A transição de estado de um momento de consolidação escreve apenas as colunas que lhe correspondem.');
            }
        });
    }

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
            'kind' => AssessmentMomentKind::class,
            'origin' => AssessmentMomentOrigin::class,
            'status' => AssessmentMomentStatus::class,
            'reference_date' => 'date',
            'interval_starts_on' => 'date',
            'interval_ends_on' => 'date',
            'basis' => 'array',
            'synthesis' => 'array',
            'statistics' => 'array',
            'version' => 'integer',
            'superseded_at' => 'datetime',
            'annulled_at' => 'datetime',
            'confirmed_at' => 'datetime',
        ];
    }

    /** Se este momento preservou a avaliação contínua do Quadro Síntese. */
    public function hasSynthesis(): bool
    {
        return $this->synthesis_hash !== null;
    }

    /** O documento congelado ainda corresponde ao seu hash (falha fechada ao abrir). */
    public function synthesisIsIntact(): bool
    {
        return $this->synthesis !== null
            && $this->synthesis_hash === CanonicalPayload::hash($this->synthesis);
    }

    /**
     * Se este momento congelou a leitura estatística da turma (M5): só os
     * consolidados depois dessa versão, e só quando foi possível lê-la.
     */
    public function hasStatistics(): bool
    {
        return $this->statistics_hash !== null;
    }

    /** O documento da leitura ainda corresponde ao seu hash (falha fechada ao abrir). */
    public function statisticsAreIntact(): bool
    {
        return $this->statistics !== null
            && $this->statistics_hash === CanonicalPayload::hash($this->statistics);
    }

    public function isValid(): bool
    {
        return $this->status === AssessmentMomentStatus::Valid;
    }

    public function isAnnulled(): bool
    {
        return $this->status === AssessmentMomentStatus::Annulled;
    }

    /**
     * Se é um registo anterior à consolidação histórica, ao qual só se
     * acrescentou o cabeçalho (ConvertLegacyAssessmentRecords): a fundamentação
     * da altura não ficou registada e uma pauta traz UMA só leitura.
     */
    public function isLegacy(): bool
    {
        return $this->origin === AssessmentMomentOrigin::LegacyConversion;
    }

    /** Se o conteúdo é uma fotografia intercalar (e não as duas pautas). */
    public function isInterim(): bool
    {
        return $this->interim_assessment_id !== null;
    }

    /** O identificador da cadeia: a primeira versão. */
    public function chainRootId(): int
    {
        return (int) ($this->root_id ?? $this->id);
    }

    /**
     * Todas as versões da mesma cadeia (incluindo esta).
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeInChainOf(Builder $query, self $moment): Builder
    {
        $root = $moment->chainRootId();

        return $query->where(function (Builder $query) use ($root): void {
            $query->where('id', $root)->orWhere('root_id', $root);
        });
    }

    /** Pertence a uma cadeia de retificação: retifica outra ou foi retificada. */
    public function isInRectificationChain(): bool
    {
        return $this->rectifies_id !== null
            || self::query()->where('rectifies_id', $this->getKey())->exists();
    }

    /**
     * @return HasMany<Report, $this>
     */
    public function reports(): HasMany
    {
        return $this->hasMany(Report::class);
    }

    /**
     * @return BelongsTo<SchoolClass, $this>
     */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }

    /**
     * @return BelongsTo<AcademicPeriod, $this>
     */
    public function academicPeriod(): BelongsTo
    {
        return $this->belongsTo(AcademicPeriod::class);
    }

    /**
     * @return BelongsTo<EvaluationSheetExport, $this>
     */
    public function periodSheet(): BelongsTo
    {
        return $this->belongsTo(EvaluationSheetExport::class, 'period_sheet_id');
    }

    /**
     * @return BelongsTo<EvaluationSheetExport, $this>
     */
    public function accumulatedSheet(): BelongsTo
    {
        return $this->belongsTo(EvaluationSheetExport::class, 'accumulated_sheet_id');
    }

    /**
     * @return BelongsTo<InterimAssessment, $this>
     */
    public function interimAssessment(): BelongsTo
    {
        return $this->belongsTo(InterimAssessment::class);
    }

    /**
     * @return BelongsTo<AssessmentProfileVersion, $this>
     */
    public function profileVersion(): BelongsTo
    {
        return $this->belongsTo(AssessmentProfileVersion::class, 'assessment_profile_version_id');
    }

    /**
     * A primeira versão da cadeia (null nela própria).
     *
     * @return BelongsTo<self, $this>
     */
    public function root(): BelongsTo
    {
        return $this->belongsTo(self::class, 'root_id');
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function rectifies(): BelongsTo
    {
        return $this->belongsTo(self::class, 'rectifies_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function annuller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'annulled_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }
}
