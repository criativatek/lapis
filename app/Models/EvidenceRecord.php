<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One logbook entry (§14). Qualitative, never a grade — no path into the
 * calculation. Tied to a class, optionally to one student and one domain.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $class_id
 * @property int|null $enrollment_id
 * @property int|null $academic_period_id
 * @property int|null $domain_id
 * @property int|null $quick_rating_scale_level_id
 * @property Carbon $occurred_at
 * @property EvidenceKind $kind
 * @property HomeworkStatus|null $homework_status
 * @property ParticipationLevel|null $participation_level
 * @property ActivityEvaluation|null $activity_evaluation
 * @property bool|null $activity_include_in_report
 * @property DisciplinarySeverity|null $disciplinary_severity
 * @property string|null $severity_scheme
 * @property UnavailabilityReason|null $unavailability_reason
 * @property list<string>|null $quick_phrases
 * @property int|null $lesson_id
 * @property string $description
 * @property int|null $created_by
 * @property-read Collection<int, EvidenceRecordMaterial> $materials
 * @property-read Collection<int, EvidenceRecord> $motivatingFacts
 * @property-read Collection<int, EvidenceRecord> $consequences
 */
#[Fillable([
    'class_id', 'enrollment_id', 'academic_period_id', 'domain_id',
    'quick_rating_scale_level_id', 'occurred_at', 'kind', 'disciplinary_severity', 'severity_scheme',
    'homework_status', 'participation_level', 'activity_evaluation', 'activity_include_in_report',
    'unavailability_reason', 'quick_phrases', 'lesson_id',
    'description', 'created_by', 'submission_key', 'submission_slot',
])]
class EvidenceRecord extends Model
{
    use BelongsToOrganization, HasUlids, SoftDeletes;

    /**
     * AS LIGAÇÕES ADVERTÊNCIA ↔ FACTO NUNCA SOBREVIVEM A UM DOS DOIS (condição 1 da coordenação).
     * Eliminar um registo — soft delete pela linha, «Desfazer», a grelha de TPC, uma limpeza, o
     * back-office — apaga FISICAMENTE as suas ligações, nos dois sentidos; por isso um restauro
     * nunca as ressuscita. A advertência de um facto eliminado fica (passa a autónoma); os factos de
     * uma advertência anulada ficam. Pelo construtor de consultas e não pelo modelo: o evento pode
     * correr sem organização resolvida (fecho de conta), e o id do registo já é a fronteira.
     * Um `forceDelete()` chega aqui também; a cascata da chave estrangeira cobre o resto.
     */
    protected static function booted(): void
    {
        static::deleting(function (EvidenceRecord $record): void {
            DB::table('evidence_record_consequences')
                ->where('consequence_record_id', $record->getKey())
                ->orWhere('fact_record_id', $record->getKey())
                ->delete();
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
            'occurred_at' => 'datetime',
            // Texto livre sobre um aluno, cifrado em repouso (0.294.0).
            'description' => 'encrypted',
            'kind' => EvidenceKind::class,
            'disciplinary_severity' => DisciplinarySeverity::class,
            'homework_status' => HomeworkStatus::class,
            'participation_level' => ParticipationLevel::class,
            'activity_evaluation' => ActivityEvaluation::class,
            'activity_include_in_report' => 'boolean',
            'unavailability_reason' => UnavailabilityReason::class,
            'quick_phrases' => 'array',
        ];
    }

    /**
     * @return BelongsTo<SchoolClass, $this>
     */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }

    /**
     * @return BelongsTo<Enrollment, $this>
     */
    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }

    /**
     * @return BelongsTo<Domain, $this>
     */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    /**
     * A aula de onde o registo partiu (Fase 1), se partiu de uma. Sempre da mesma turma.
     *
     * @return BelongsTo<Lesson, $this>
     */
    public function lesson(): BelongsTo
    {
        return $this->belongsTo(Lesson::class);
    }

    /**
     * Os materiais da situação (falta de material, equipamento indisponível), pela ordem em que
     * foram guardados.
     *
     * @return HasMany<EvidenceRecordMaterial, $this>
     */
    public function materials(): HasMany
    {
        return $this->hasMany(EvidenceRecordMaterial::class)->orderBy('id');
    }

    /**
     * O rótulo da gravidade COMO ESTE REGISTO A LÊ: um G2 anterior a 2026-12 continua «Advertência /
     * Falta de material (G2)»; um novo é «Advertência (G2)». Todo o ecrã, exportação ou minuta que
     * mostra a gravidade de um registo passa por aqui — nunca por `disciplinary_severity->label()`.
     */
    public function severityLabel(): ?string
    {
        return $this->disciplinary_severity?->labelFor($this->severity_scheme);
    }

    /** Uma advertência é uma ocorrência disciplinar G2 — não há um tipo próprio (desenho §1.1). */
    public function isWarning(): bool
    {
        return $this->kind === EvidenceKind::Incident && $this->disciplinary_severity === DisciplinarySeverity::Grade2;
    }

    /**
     * Uma advertência a que se podem associar factos: um G2 escrito com o esquema de 2026-12. Um
     * G2 histórico («Advertência / Falta de material (G2)») nunca se associa — decisão da
     * coordenação sobre a revisão da #494.
     */
    public function isLinkableWarning(): bool
    {
        return $this->isWarning() && $this->severity_scheme === DisciplinarySeverity::CURRENT_SCHEME;
    }

    /**
     * Um facto que pode motivar uma advertência: atraso, falta de material, TPC não ou parcialmente
     * realizado, observação comportamental. O equipamento indisponível NUNCA: não é imputável ao
     * aluno (condição 5).
     */
    public function isWarningEligibleFact(): bool
    {
        return self::kindCanMotivateWarning($this->kind, $this->homework_status);
    }

    public static function kindCanMotivateWarning(?EvidenceKind $kind, ?HomeworkStatus $homeworkStatus): bool
    {
        return match ($kind) {
            EvidenceKind::Lateness, EvidenceKind::MissingMaterial, EvidenceKind::BehaviourObservation => true,
            EvidenceKind::Homework => in_array($homeworkStatus, [HomeworkStatus::NotDone, HomeworkStatus::PartiallyDone], true),
            default => false,
        };
    }

    /**
     * Numa advertência: os factos que a motivaram, por data. Só registos vivos dos dois lados —
     * o escopo do soft delete aplica-se ao facto, e a ligação de uma advertência eliminada já não
     * existe (defesa em profundidade, a par do `deleting`).
     *
     * @return BelongsToMany<EvidenceRecord, $this>
     */
    public function motivatingFacts(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'evidence_record_consequences', 'consequence_record_id', 'fact_record_id')
            ->withTimestamps()
            ->orderBy('evidence_records.occurred_at')
            ->orderBy('evidence_records.id');
    }

    /**
     * Num facto: a advertência que motivou (no máximo uma — `UNIQUE fact_record_id`), viva.
     *
     * TODO(frases dos relatórios, depois da #407 e com a lapis-d2): os compositores de registos
     * usam esta relação para dizer «…tendo sido aplicada uma advertência na sequência da terceira
     * ocorrência» SÓ quando a ligação existe (desenho §3). As frases não mudam nesta versão.
     *
     * @return BelongsToMany<EvidenceRecord, $this>
     */
    public function consequences(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'evidence_record_consequences', 'fact_record_id', 'consequence_record_id')
            ->withTimestamps();
    }

    /**
     * @param  Builder<EvidenceRecord>  $query
     * @return Builder<EvidenceRecord>
     */
    public function scopeForClass(Builder $query, int $classId): Builder
    {
        return $query->where('class_id', $classId);
    }

    /**
     * Null keeps every record (student-specific and class-wide alike) — a
     * "no filter" default, never an accidental "class-wide only" filter.
     *
     * @param  Builder<EvidenceRecord>  $query
     * @return Builder<EvidenceRecord>
     */
    public function scopeForEnrollmentOrWholeClass(Builder $query, ?int $enrollmentId): Builder
    {
        if ($enrollmentId === null) {
            return $query;
        }

        return $query->where('enrollment_id', $enrollmentId);
    }

    /**
     * OS REGISTOS QUE OCORRERAM NO PERÍODO, PELA DATA DA OCORRÊNCIA (V1).
     *
     * A data é a única fonte. `academic_period_id` nunca foi preenchido pela interface (nem pelo
     * formulário, nem pela grelha de TPC), e um filtro por essa coluna deixava os relatórios de
     * período sem registos. Um registo retroativo, importado ou feito noutro dispositivo entra pelo
     * dia em que aconteceu, e uma mudança das datas do período é lida no momento da composição.
     *
     * OS DOIS LIMITES ENTRAM, DIA INTEIRO. `ends_on` é uma data (00:00): um `whereBetween` sobre ela
     * deixava de fora tudo o que foi registado no último dia depois da meia-noite. Por isso o fim é
     * o início do dia seguinte, exclusivo.
     *
     * @param  Builder<EvidenceRecord>  $query
     * @return Builder<EvidenceRecord>
     */
    public function scopeInPeriod(Builder $query, AcademicPeriod $period): Builder
    {
        return $query
            ->where('occurred_at', '>=', $period->starts_on->copy()->startOfDay())
            ->where('occurred_at', '<', $period->ends_on->copy()->addDay()->startOfDay());
    }

    /**
     * Os registos cuja data não cai em NENHUM dos períodos dados — tipicamente as interrupções
     * letivas, ou os dias antes do início do primeiro período. Não pertencem a nenhum relatório de
     * período; os relatórios do período dizem quantos são, para que ninguém os dê por perdidos.
     *
     * @param  Builder<EvidenceRecord>  $query
     * @param  iterable<AcademicPeriod>  $periods
     * @return Builder<EvidenceRecord>
     */
    public function scopeOutsidePeriods(Builder $query, iterable $periods): Builder
    {
        return $query->whereNot(function (Builder $inAny) use ($periods): void {
            $any = false;

            foreach ($periods as $period) {
                $any = true;
                $inAny->orWhere(fn (Builder $inThis) => $inThis->inPeriod($period));
            }

            if (! $any) {
                // Sem períodos, nada está dentro de um: a negação de «falso» deixa passar tudo.
                $inAny->whereRaw('1 = 0');
            }
        });
    }

    /**
     * Resolves the group's member kinds from EvidenceKind::group() itself —
     * one place decides what belongs to a group, this just asks it.
     *
     * @param  Builder<EvidenceRecord>  $query
     * @return Builder<EvidenceRecord>
     */
    public function scopeInGroup(Builder $query, EvidenceInternalGroup $group): Builder
    {
        $kinds = array_values(array_filter(
            EvidenceKind::cases(),
            fn (EvidenceKind $kind) => $kind->group() === $group,
        ));

        return $query->whereIn('kind', array_map(fn (EvidenceKind $kind) => $kind->value, $kinds));
    }

    /**
     * O QUE PODE ENTRAR NUM RELATÓRIO — a regra única de todas as fontes (totais, tipos,
     * sentidos, cronologia e texto). Só uma ATIVIDADE pode ser excluída («Excluir dos
     * relatórios»), e só com um `false` explícito: sem escolha, é incluída (Q9). Nos outros
     * tipos o campo não significa nada — um restauro antigo gravou `false` em todos.
     *
     * @param  Builder<EvidenceRecord>  $query
     * @return Builder<EvidenceRecord>
     */
    public function scopeReportable(Builder $query): Builder
    {
        return $query->where(fn (Builder $reportable) => $reportable
            ->where('kind', '!=', EvidenceKind::Activity->value)
            ->orWhereNull('activity_include_in_report')
            ->orWhere('activity_include_in_report', true));
    }
}
