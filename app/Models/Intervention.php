<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Support\Interventions\InterventionLegalFramework;
use App\Support\Interventions\LegalMapping;
use App\Support\Interventions\MeasuresReachingEnrollment;
use App\Support\Interventions\PedagogicalText;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A deliberate pedagogical action taken in response to a need, a difficulty, a
 * goal or a context (§14) — one-off or ongoing, for a student, a group or a
 * whole class, optionally framed pedagogically/legally and optionally appraised
 * for effectiveness afterwards.
 *
 * An intervention is what the teacher DID. That is what separates it from an
 * EvidenceRecord, which is what the teacher OBSERVED. Neither ever enters the
 * calculation: no weight, no points, no FK into results (§14.3). If a support
 * action must ever influence a grade, the route is an instrument with
 * `counts_toward_classification` — explicit and weighted, never a side effect.
 *
 * @property int $id
 * @property string $ulid
 * @property string|null $created_batch_ulid
 * @property int $organization_id
 * @property int|null $class_id
 * @property int|null $student_id
 * @property int|null $accompaniment_id
 * @property string|null $application_context
 * @property string|null $class_guidance
 * @property string|null $curricular_changes
 * @property string|null $curricular_expectations
 * @property string|null $curricular_assessment
 * @property int|null $enrollment_id
 * @property int|null $academic_period_id
 * @property int|null $domain_id
 * @property InterventionTargetType $target_type
 * @property InterventionType|null $intervention_type
 * @property string|null $intervention_type_label
 * @property InterventionPurpose|null $purpose
 * @property string|null $motive_code
 * @property string|null $motive_label
 * @property string|null $strategy_code
 * @property string|null $strategy_label
 * @property string|null $objective
 * @property Carbon|null $review_on
 * @property string|null $frequency
 * @property string|null $tracking_indicator
 * @property InterventionDomainRelation $domain_relation
 * @property string $title
 * @property string|null $description
 * @property InterventionDescriptionSource $description_source
 * @property InterventionStatus $status
 * @property Carbon $started_on
 * @property Carbon|null $expected_end_on
 * @property Carbon|null $concluded_on
 * @property bool $include_in_report
 * @property bool $available_for_reports
 * @property SupportMeasureLevel|null $support_measure_level
 * @property SupportMeasureCode|null $support_measure_code
 * @property EvaluationAdaptationCode|null $evaluation_adaptation_code
 * @property LegalMappingSource|null $legal_mapping_source
 * @property string|null $legal_framework_code
 * @property int|null $created_by
 * @property InterventionOrigin|null $origin
 */
#[Fillable([
    'created_batch_ulid', 'class_id', 'enrollment_id', 'academic_period_id', 'domain_id',
    'target_type', 'intervention_type', 'intervention_type_label', 'purpose', 'domain_relation',
    'motive_code', 'motive_label', 'strategy_code', 'strategy_label', 'objective',
    'title', 'description', 'description_source', 'origin',
    'status', 'started_on', 'expected_end_on', 'review_on', 'concluded_on',
    'frequency', 'tracking_indicator', 'application_context',
    'curricular_changes', 'curricular_expectations', 'curricular_assessment',
    'include_in_report', 'available_for_reports',
    'support_measure_level', 'support_measure_code', 'evaluation_adaptation_code',
    'legal_mapping_source', 'legal_framework_code', 'created_by',
])]
class Intervention extends Model
{
    use BelongsToOrganization, HasUlids, SoftDeletes;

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
            'target_type' => InterventionTargetType::class,
            'intervention_type' => InterventionType::class,
            'purpose' => InterventionPurpose::class,
            'domain_relation' => InterventionDomainRelation::class,
            'description_source' => InterventionDescriptionSource::class,
            'origin' => InterventionOrigin::class,
            'status' => InterventionStatus::class,
            'started_on' => 'date',
            'expected_end_on' => 'date',
            'review_on' => 'date',
            'concluded_on' => 'date',
            'include_in_report' => 'boolean',
            'available_for_reports' => 'boolean',
            'support_measure_level' => SupportMeasureLevel::class,
            'support_measure_code' => SupportMeasureCode::class,
            'evaluation_adaptation_code' => EvaluationAdaptationCode::class,
            'legal_mapping_source' => LegalMappingSource::class,
            // Texto livre sobre uma criança, cifrado em repouso (0.294.0). Nunca se filtra nem se ordena por SQL.
            'title' => 'encrypted',
            'description' => 'encrypted',
            'objective' => 'encrypted',
            'motive_label' => 'encrypted',
            'strategy_label' => 'encrypted',
            'frequency' => 'encrypted',
            'tracking_indicator' => 'encrypted',
            'application_context' => 'encrypted',
            'class_guidance' => 'encrypted',
            // O conteúdo de uma adaptação curricular (CurricularAdaptationContent).
            'curricular_changes' => 'encrypted',
            'curricular_expectations' => 'encrypted',
            'curricular_assessment' => 'encrypted',
        ];
    }

    /**
     * Ancorada no ALUNO, num acompanhamento (E13, incremento F), e não numa turma.
     * As duas âncoras excluem-se (CHECK em MySQL; a aplicação garante-o por si).
     */
    public function isStudentAnchored(): bool
    {
        return $this->class_id === null && $this->accompaniment_id !== null;
    }

    /**
     * O aluno de uma medida ancorada no acompanhamento. Numa medida da turma é nulo:
     * o aluno lê-se pelas inscrições.
     *
     * @return BelongsTo<Student, $this>
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /**
     * O acompanhamento a que a medida está ancorada. Terminado o acompanhamento, a
     * medida fica como HISTÓRIA dele: lê-se, não se escreve, e só um «Continuar esta
     * medida» expresso a volta a ancorar num acompanhamento vigente.
     *
     * @return BelongsTo<Accompaniment, $this>
     */
    public function accompaniment(): BelongsTo
    {
        return $this->belongsTo(Accompaniment::class);
    }

    /**
     * As disciplinas da organização a que uma medida ancorada no aluno se aplica.
     * Nenhuma = todas as disciplinas.
     *
     * @return BelongsToMany<Subject, $this>
     */
    public function subjects(): BelongsToMany
    {
        return $this->belongsToMany(Subject::class, 'intervention_subjects')
            ->withTimestamps();
    }

    /**
     * Os profissionais da organização, nomeados, que também implementam a medida.
     *
     * @return BelongsToMany<User, $this>
     */
    public function responsibles(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'intervention_responsibles')
            ->withTimestamps();
    }

    /**
     * Os objetivos individuais que esta medida serve (EE06; MeasureGoalLinks). Numa medida da
     * turma, só os de alunos que ela nomeia. QUEM LÊ CADA OBJETIVO decide-se em
     * MeasureGoalLinks, nunca aqui: a ligação não abre nada.
     *
     * @return BelongsToMany<StudentGoal, $this>
     */
    public function goals(): BelongsToMany
    {
        return $this->belongsToMany(StudentGoal::class, 'intervention_student_goals', 'intervention_id', 'student_goal_id')
            ->withTimestamps();
    }

    /**
     * Só as medidas da turma (as de sempre).
     *
     * @param  Builder<Intervention>  $query
     */
    public function scopeClassAnchored(Builder $query): void
    {
        $query->whereNotNull($query->getModel()->qualifyColumn('class_id'));
    }

    /**
     * Só as medidas ancoradas no aluno, num acompanhamento.
     *
     * @param  Builder<Intervention>  $query
     */
    public function scopeStudentAnchored(Builder $query): void
    {
        $query->whereNull($query->getModel()->qualifyColumn('class_id'))
            ->whereNotNull($query->getModel()->qualifyColumn('accompaniment_id'));
    }

    /**
     * @return BelongsTo<SchoolClass, $this>
     */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }

    /**
     * The canonical list of participants. A student intervention has one, a
     * group two or more, a class-wide one none — the class itself is the
     * target, so naming every enrollment would only rot as students join or
     * leave.
     *
     * @return BelongsToMany<Enrollment, $this>
     */
    public function participants(): BelongsToMany
    {
        return $this->belongsToMany(Enrollment::class, 'intervention_enrollment')->withTimestamps();
    }

    /**
     * Legal support measures attached to this one independent intervention.
     *
     * `created_batch_ulid` only describes how records were introduced. It must
     * never be used as a relationship or to propagate lifecycle, framing,
     * completion, reviews, or reporting state between interventions.
     *
     * @return HasMany<InterventionSupportMeasure, $this>
     */
    public function supportMeasures(): HasMany
    {
        return $this->hasMany(InterventionSupportMeasure::class)->orderBy('id');
    }

    /**
     * The single-student column kept from the original schema. Still written
     * for target_type = student so pre-existing code and rows keep working;
     * `participants()` is what new code should read.
     *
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
     * Who registered it — meaningful once a class has more than one teacher.
     *
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The follow-ups, newest first.
     *
     * A HISTORY, NOT A FIELD. Each one is what was observed on a day, and a
     * later one never replaces an earlier one — «continua a precisar de apoio na
     * revisão» in March and «maior autonomia» in April are both true, of
     * different days, and an intervention that kept only the latest would have
     * thrown away the part that shows movement (§23, §28, §97).
     *
     * @return HasMany<InterventionReview, $this>
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(InterventionReview::class)
            ->orderByDesc('reviewed_on')
            ->orderByDesc('id');
    }

    /**
     * A observação que fundamentou a medida, quando nasceu de uma leitura de resultados (E17, P2).
     * Facultativa e imutável.
     *
     * @return HasOne<InterventionReadingAnchor, $this>
     */
    public function readingAnchor(): HasOne
    {
        return $this->hasOne(InterventionReadingAnchor::class);
    }

    /**
     * The appraisal that stands right now: the most recent follow-up that made
     * one.
     *
     * DERIVED, NEVER STORED (§59). A second column holding «the current rating»
     * is a second answer to a question the follow-ups already answer, and the
     * two would disagree the first time somebody corrected an old note. A
     * follow-up that only observed and did not judge is skipped rather than
     * treated as «no longer rated».
     */
    public function currentEffectiveness(): ?InterventionEffectiveness
    {
        foreach ($this->reviews as $review) {
            if ($review->effectiveness !== null) {
                return $review->effectiveness;
            }
        }

        return null;
    }

    /**
     * Whether the teacher's own review date has arrived on something still open,
     * or the measure's stated validity has ended without a review since.
     *
     * THE DATES ARE THE TEACHER'S AND THE ONLY SOURCE OF PENDENCY. There is no
     * «thirty days without a follow-up» rule anywhere in this module: an
     * intervention that has run quietly since October is not neglected, and a
     * number nobody chose would put a badge on it saying otherwise (§22, §37).
     * The end of validity is a date the teacher also chose («Fim previsto»): it
     * never closes the measure, it only asks for a look (see validityEnded()).
     *
     * A concluded, suspended or cancelled intervention is never pending — its
     * review date is history like the rest of it.
     */
    public function needsReview(?CarbonInterface $on = null): bool
    {
        if (! $this->status->isOpen()) {
            return false;
        }

        $today = ($on ?? Carbon::now())->startOfDay();

        if ($this->review_on !== null && ! $this->review_on->isAfter($today)) {
            return true;
        }

        return $this->validityEndedUnreviewed($today);
    }

    /**
     * Whether the stated end of validity has passed on something still open.
     * A cue, never a state change: the measure is NOT closed automatically.
     */
    public function validityEnded(?CarbonInterface $on = null): bool
    {
        if ($this->expected_end_on === null || ! $this->status->isOpen()) {
            return false;
        }

        return $this->expected_end_on->isBefore(($on ?? Carbon::now())->startOfDay());
    }

    /**
     * The end of validity has passed AND nobody has reviewed the measure since.
     * A review dated on or after the end date answers the cue: the measure
     * enters the pending list once, and leaves it when the teacher looks at it
     * (and, if they keep it going, sets a new end date or a review date).
     */
    protected function validityEndedUnreviewed(CarbonInterface $today): bool
    {
        if (! $this->validityEnded($today)) {
            return false;
        }

        return ! $this->reviews->contains(
            fn (InterventionReview $review): bool => ! $review->reviewed_on->isBefore($this->expected_end_on),
        );
    }

    /**
     * Interventions whose review date has come and gone, or whose validity has
     * ended with no review since, and that are still running.
     *
     * @param  Builder<Intervention>  $query
     */
    public function scopeNeedingReview(Builder $query, ?CarbonInterface $on = null): void
    {
        $today = ($on ?? Carbon::now())->startOfDay();

        $query
            ->whereIn('status', [InterventionStatus::New->value, InterventionStatus::InProgress->value])
            ->where(function (Builder $due) use ($today): void {
                $due
                    ->where(fn (Builder $date) => $date
                        ->whereNotNull('review_on')
                        ->whereDate('review_on', '<=', $today))
                    ->orWhere(fn (Builder $ended) => $ended
                        ->whereNotNull('expected_end_on')
                        ->whereDate('expected_end_on', '<', $today)
                        ->whereDoesntHave('reviews', fn (Builder $reviews) => $reviews
                            ->whereColumn('intervention_reviews.reviewed_on', '>=', 'interventions.expected_end_on')));
            });
    }

    /**
     * How this intervention should be named on a screen, or NULL when it has no
     * name of its own.
     *
     * THE STRATEGY FIRST, because that is what the teacher did and what they
     * will recognise in a list. The catalogue type is a classification and the
     * title is what older rows have; each is used only when the one before it
     * has nothing to say.
     *
     * EVERY CANDIDATE GOES THROUGH PedagogicalText. A stored title is not
     * automatically content: one real row carries «Legado sem dominio», written
     * by an old process to fill a NOT NULL column, and putting it after a
     * student's name reads as a category somebody chose. When nothing survives,
     * the answer is null — the row is named by its participants and its date,
     * which is all it ever actually said (§1, §3).
     */
    /**
     * The designation of this intervention's TYPE, as it read when the
     * intervention was recorded.
     *
     * Snapshot first, live enum only as a fallback. The fallback is not a
     * degraded answer — it is the right one for a record made before this was
     * stored, and it is what every report did for all of them until now.
     *
     * This is what a report must use to label a group of interventions.
     * Reading the enum directly means a future rename silently rewrites how
     * records made years earlier are described; reading `title` instead means
     * free text and old import placeholders get printed as pedagogical
     * categories, which is a bug this codebase has already shipped once.
     */
    public function typeLabel(): ?string
    {
        if ($this->intervention_type_label !== null && trim($this->intervention_type_label) !== '') {
            return $this->intervention_type_label;
        }

        return $this->intervention_type?->label();
    }

    public function pedagogicalTitle(): ?string
    {
        foreach ([$this->strategy_label, $this->title, $this->typeLabel()] as $candidate) {
            $meaningful = PedagogicalText::meaningful($candidate);

            if ($meaningful !== null) {
                return $meaningful;
            }
        }

        return null;
    }

    /**
     * The same name, for the places that need a string rather than a gap — an
     * audit summary, a log line. A screen uses pedagogicalTitle() and renders
     * nothing when it is null.
     */
    public function displayTitle(): string
    {
        return $this->pedagogicalTitle() ?? __('Intervenção');
    }

    /**
     * What to write about domains in a compact list, or nothing.
     *
     * «Sem domínio específico» is a truthful sentence and still the wrong thing
     * to print: in a list it occupies the place a domain name would, and reads
     * as one. «Todos os domínios» is different — it is a statement the teacher
     * made, and it stays (§5).
     */
    public function domainLabel(): ?string
    {
        if ($this->domain_relation === InterventionDomainRelation::All) {
            return __('Todos os domínios');
        }

        return $this->domain_relation === InterventionDomainRelation::Specific
            ? $this->domain?->name
            : null;
    }

    /**
     * The transversal area, derived from the catalogue rather than stored, so
     * reclassifying a type updates every intervention consistently instead of
     * leaving old rows behind (§6). Null only for rows created before the
     * catalogue existed, which carry a free-text title instead.
     */
    public function context(): ?InterventionContext
    {
        return $this->intervention_type?->context();
    }

    /**
     * What a framework would propose for this intervention's type — the
     * suggestion, not the decision. What was actually decided lives in the
     * support_measure_* / evaluation_adaptation_code columns and is never
     * recomputed, so changing law cannot rewrite history.
     *
     * The framework is passed in rather than looked up here: which one applies
     * depends on the organization's jurisdiction and on this intervention's own
     * `started_on`, and the model has no business resolving either.
     */
    public function catalogueLegalMapping(InterventionLegalFramework $framework): ?LegalMapping
    {
        return $this->intervention_type === null ? null : $framework->mappingFor($this->intervention_type);
    }

    /**
     * Whether a legal framing was actually settled on this intervention. A
     * contextual suggestion the teacher never confirmed is not stored at all,
     * so it can never make this true (§12.2).
     */
    public function hasConfirmedLegalFraming(): bool
    {
        return $this->legal_mapping_source !== null;
    }

    /**
     * @param  Builder<Intervention>  $query
     */
    public function scopeForClass(Builder $query, int $classId): void
    {
        $query->where('class_id', $classId);
    }

    /**
     * Interventions that reach a given student. The ONE answer to «which
     * measures reach this enrollment?» lives in MeasuresReachingEnrollment;
     * this scope only exposes it to a query.
     *
     * @param  Builder<Intervention>  $query
     */
    public function scopeForEnrollment(Builder $query, int $enrollmentId): void
    {
        MeasuresReachingEnrollment::constrain($query, $enrollmentId);
    }

    /**
     * @param  Builder<Intervention>  $query
     */
    public function scopeInPeriod(Builder $query, AcademicPeriod $period): void
    {
        $query->whereBetween('started_on', [$period->starts_on, $period->ends_on]);
    }

    /**
     * Interventions whose type belongs to a context. Resolved through
     * InterventionType::context() rather than a stored column, so the enum
     * stays the only place the classification is written down (§7).
     *
     * @param  Builder<Intervention>  $query
     */
    public function scopeByContext(Builder $query, InterventionContext $context): void
    {
        $types = array_values(array_filter(
            InterventionType::cases(),
            fn (InterventionType $type) => $type->context() === $context,
        ));

        $query->whereIn('intervention_type', array_column($types, 'value'));
    }

    /**
     * @param  Builder<Intervention>  $query
     */
    public function scopeByDomain(Builder $query, int $domainId): void
    {
        $query->where('domain_id', $domainId);
    }

    /**
     * The interventions a future report may draw on. Elegibility only: nothing
     * here copies text into a report, and Relatórios is untouched by this
     * delivery (§9, §23).
     *
     * @param  Builder<Intervention>  $query
     */
    public function scopeAvailableForReports(Builder $query): void
    {
        $query->where('available_for_reports', true);
    }

    /**
     * Only interventions whose legal framing was actually settled — a
     * suggestion never reaches this scope, because it is never stored.
     *
     * @param  Builder<Intervention>  $query
     */
    public function scopeBySupportMeasureLevel(Builder $query, SupportMeasureLevel $level): void
    {
        $query->whereHas('supportMeasures', fn (Builder $measures) => $measures
            ->where('support_measure_level', $level)
            ->whereNotNull('legal_mapping_source'));
    }
}
