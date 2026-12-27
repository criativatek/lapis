<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Carbon\CarbonInterface;
use Database\Factories\EnrollmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A student's enrollment in a class — the axis of all results. A result never
 * links to a student directly; it belongs to the (student, class) pair (§11.4).
 * enrolled_on is the entry date the calculation engine depends on for late entry.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $class_id
 * @property int $student_id
 * @property int|null $class_number
 * @property Carbon $enrolled_on
 * @property Carbon|null $left_on
 * @property EnrollmentStatus $status
 * @property EnrollmentStatusReason|null $status_reason
 * @property bool $is_late_entry
 * @property string|null $late_entry_note
 * @property string|null $import_note
 * @property bool|null $include_evidence_in_report
 * @property Carbon|null $late_assessment_authorized_at
 * @property int|null $late_assessment_authorized_by
 * @property string|null $late_assessment_reason
 */
#[Fillable(['class_id', 'student_id', 'class_number', 'enrolled_on', 'left_on', 'status', 'status_reason', 'is_late_entry', 'late_entry_note', 'import_note', 'include_evidence_in_report'])]
class Enrollment extends Model
{
    /** @use HasFactory<EnrollmentFactory> */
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
     * Of these enrollment ids, the ones that do NOT accept the scores of an
     * assessment applied on `$appliedOn`.
     *
     * The batch form of `scoreRefusalFor()`, in one query, for the write paths
     * that take many enrollments at once (RecordScores and the correction
     * import, which asks BEFORE it builds anything).
     *
     * @param  array<int, int|string>  $enrollmentIds
     * @return Collection<int, Enrollment>
     */
    public static function refusingScoresAppliedOn(array $enrollmentIds, ?CarbonInterface $appliedOn): Collection
    {
        return self::query()
            ->whereKey(array_values(array_unique(array_map('intval', $enrollmentIds))))
            ->get()
            ->reject(fn (Enrollment $enrollment): bool => $enrollment->acceptsScoresAppliedOn($appliedOn))
            ->values();
    }

    /**
     * Só as inscrições em turmas da escola: uma inscrição numa unidade curricular do Ensino
     * Superior não entra nas leituras de apresentação da escola (horário, listas, sínteses).
     *
     * @param  Builder<Enrollment>  $query
     */
    public function scopeInSchool(Builder $query): void
    {
        $query->whereIn('class_id', SchoolClass::query()->inSchool()->select('classes.id'));
    }

    /** Anulada por engano (Ensino Superior): a linha e o que lhe está associado ficam guardados. */
    public function isAnnulled(): bool
    {
        return $this->status_reason === EnrollmentStatusReason::AnnulledByMistake;
    }

    /** @param  Builder<Enrollment>  $query */
    public function scopeNotAnnulled(Builder $query): void
    {
        $query->where(fn (Builder $inner) => $inner
            ->whereNull('status_reason')
            ->orWhere('status_reason', '!=', EnrollmentStatusReason::AnnulledByMistake));
    }

    /**
     * The enrolments that are part of the class today.
     *
     * The one place the rule is written. `EnrollmentStatus::isCurrent()` is its
     * in-memory twin, and both state it positively: a status added later is
     * not current until somebody says so (§2, §9, §10).
     *
     * @param  Builder<Enrollment>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', EnrollmentStatus::Active);
    }

    /**
     * As inscrições que faziam parte da turma NAQUELE DIA.
     *
     * A pergunta datada, que `scopeActive()` acima não responde: `status` diz
     * onde a inscrição está hoje, e `enrolled_on`/`left_on` dizem entre que
     * dias ela esteve. Quem materializa a presença de uma aula de 12 de
     * novembro precisa das duas coisas ao mesmo tempo.
     *
     * O PREDICADO JÁ EXISTIA, ESPALHADO. AssessmentSummaryQuery,
     * BuildClassElements, ClassResultsCalculator e InstrumentCompleteness
     * escrevem-no em memória, cada um por si, contra a data de aplicação de um
     * elemento. Este scope é a mesma regra dita uma vez em SQL, para quem
     * precisa dela como consulta; os quatro sítios da avaliação ficam
     * exatamente como estão — nada aqui muda um único número de uma pauta.
     *
     * `whereDate` nos dois lados: são colunas `date` guardadas como
     * «Y-m-d 00:00:00», e a comparação textual contra um limite «Y-m-d»
     * perderia a inscrição que começa nesse mesmo dia.
     *
     * @param  Builder<Enrollment>  $query
     */
    public function scopeEnrolledOn(Builder $query, string $date): void
    {
        $query->whereDate('enrolled_on', '<=', $date)
            ->where(fn (Builder $inner) => $inner
                ->whereNull('left_on')
                ->orWhereDate('left_on', '>=', $date));
    }

    /**
     * A ordem da turma: pelo número de turma, com um desempate estável.
     *
     * UM SÓ SÍTIO PARA A ORDEM EM QUE OS ALUNOS APARECEM — grelha, exportações
     * e emparelhamento têm de concordar, e só concordam se ninguém deixar a
     * ordem ao acaso do motor. Duas coisas que `orderBy('class_number')` sozinho
     * não garante: (1) dois alunos com o mesmo número (ou ambos sem número)
     * ficavam por ordem indefinida, e o SQLite e o MySQL decidiam de maneira
     * diferente; (2) onde os NULL ficam — o SQLite põe-nos primeiro, o MySQL
     * também em ASC, mas isso é detalhe do motor, não contrato. Aqui um aluno
     * sem número vai SEMPRE para o fim, e o `id` desempata.
     *
     * @param  Builder<Enrollment>  $query
     */
    public function scopeInClassOrder(Builder $query): void
    {
        $query->orderByRaw('class_number is null')
            ->orderBy('class_number')
            ->orderBy('id');
    }

    protected function casts(): array
    {
        return [
            'enrolled_on' => 'date',
            'left_on' => 'date',
            'status' => EnrollmentStatus::class,
            'status_reason' => EnrollmentStatusReason::class,
            'is_late_entry' => 'boolean',
            'include_evidence_in_report' => 'boolean',
            'late_assessment_authorized_at' => 'datetime',
        ];
    }

    /**
     * Why the SCORES of an assessment applied on `$appliedOn` may not be entered
     * or corrected for this enrollment; null when they may.
     *
     * The one place the score rule lives. Recording the results of an assessment
     * the student actually sat is not a «new assessment», so a former student
     * keeps the right to have those results entered when it is PROVABLE that the
     * instrument predates the exit:
     *  - the student is current; or
     *  - an exceptional authorization exists; or
     *  - there is an exit date and the instrument was applied on or before it.
     * No exit date (or no applied date) is not provable, so the authorization is
     * still required: a date is never inferred or defaulted.
     */
    public function scoreRefusalFor(?CarbonInterface $appliedOn): ?ScoreRefusal
    {
        if ($this->status->isCurrent() || $this->late_assessment_authorized_at !== null) {
            return null;
        }

        if ($this->left_on === null) {
            return ScoreRefusal::NoExitDate;
        }

        if ($appliedOn === null) {
            return ScoreRefusal::AppliedDateUnknown;
        }

        return $appliedOn->toDateString() <= $this->left_on->toDateString()
            ? null
            : ScoreRefusal::AppliedAfterExit;
    }

    public function acceptsScoresAppliedOn(?CarbonInterface $appliedOn): bool
    {
        return $this->scoreRefusalFor($appliedOn) === null;
    }

    public function acceptsScoresFor(Instrument $instrument): bool
    {
        return $this->acceptsScoresAppliedOn($instrument->applied_on);
    }

    /**
     * Whether NEW SELF-ASSESSMENT data may be entered for this enrollment.
     *
     * The self-assessment rule (product-direction §4.2): a student who no
     * longer attends keeps a readable history but receives nothing new, unless
     * somebody with authority recorded the exceptional authorization. A
     * submission after leaving is new whatever the exit date says. Scores ask
     * `acceptsScoresFor()` instead.
     */
    public function acceptsNewAssessments(): bool
    {
        return $this->status->isCurrent() || $this->late_assessment_authorized_at !== null;
    }

    /**
     * @return BelongsTo<SchoolClass, $this>
     */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }

    /**
     * @return BelongsTo<Student, $this>
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /**
     * @return HasMany<ClassGroupMembership, $this>
     */
    public function classGroupMemberships(): HasMany
    {
        return $this->hasMany(ClassGroupMembership::class);
    }

    /**
     * @return HasMany<SubjectParticipation, $this>
     */
    public function subjectParticipations(): HasMany
    {
        return $this->hasMany(SubjectParticipation::class);
    }

    /**
     * @return HasMany<ExternalSubjectResult, $this>
     */
    public function externalSubjectResults(): HasMany
    {
        return $this->hasMany(ExternalSubjectResult::class);
    }

    /**
     * Whether this student's Evidence records show up in their class's
     * report. NULL means "no per-student override" — falls back to the
     * class's own default (SchoolClass::$include_evidence_in_report), never
     * a hidden false.
     *
     * SEM CHAMADOR, E DE PROPÓSITO. O único ecrã que alguma vez escreveu estas
     * duas colunas foi a pauta de classificações antiga, absorvida pela Pauta
     * de Avaliação; o toggle «Incluir dados que constam nos Registos do
     * professor» saiu com ela, porque nunca chegou a ser lido por nada — nem
     * pelo pipeline dos relatórios-documento, que é o sítio onde faria sentido.
     * Era uma preferência que o professor podia mudar sem que mudasse nada.
     *
     * O MÉTODO E AS COLUNAS FICAM. `enrollments.include_evidence_in_report` e
     * `classes.include_evidence_in_report` guardam escolhas reais de
     * professores reais, e não se apagam dados de ninguém por arrumação. No dia
     * em que os Registos entrarem de facto nos relatórios, a regra — override
     * do aluno, senão o valor da turma, nunca um `false` escondido — já está
     * escrita aqui e as escolhas antigas continuam lá para ser respeitadas.
     */
    public function includesEvidenceInReport(): bool
    {
        return $this->include_evidence_in_report ?? $this->schoolClass->include_evidence_in_report;
    }
}
