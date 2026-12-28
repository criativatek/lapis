<?php

namespace App\Services\HigherEducation;

use App\Domain\HigherEducation\StudentResult;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\HigherEducationComponent;
use App\Models\HigherEducationCorrection;
use App\Models\HigherEducationExamAttempt;
use App\Models\HigherEducationGrid;
use App\Models\HigherEducationImprovement;
use App\Models\HigherEducationRegime;
use App\Models\HigherEducationScoreEvent;
use App\Models\SchoolClass;
use App\Services\HigherEducation\StudentList\StudentListNormalizer;
use App\Support\Entitlements\AccessState;
use App\Support\Entitlements\Entitlements;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * As props da página de uma unidade curricular: regime, alunos, classificações,
 * melhorias, exames e os resultados simulados pelo motor. O servidor é a fonte
 * de todos os valores mostrados; a página não calcula nada.
 */
class HigherEducationUnitView
{
    public function __construct(
        private readonly ClassificationRecords $records,
        private readonly ScoreHistory $history,
        private readonly HigherEducationResults $results,
        private readonly StudentListNormalizer $normalizer,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function propsFor(SchoolClass $class): array
    {
        $class->load(['academicYear', 'subject', 'enrollments.student.identity']);

        $regime = HigherEducationRegime::query()->where('class_id', $class->id)->with('components.scores')->first();
        $improvements = HigherEducationImprovement::query()->where('class_id', $class->id)->get()->keyBy('enrollment_id');
        $examAttempts = HigherEducationExamAttempt::query()->where('class_id', $class->id)->orderBy('id')->get()->groupBy('enrollment_id');
        [$annulled, $enrollments] = $class->enrollments
            ->sortBy(fn (Enrollment $enrollment) => $this->studentName($enrollment))
            ->partition(fn (Enrollment $enrollment): bool => $enrollment->isAnnulled());
        $enrollments = $enrollments->values();
        $activeAttempts = $examAttempts->map(fn (Collection $attempts) => $attempts->where('status', '!=', HigherEducationExamAttempt::STATUS_ANNULLED));
        $annulments = $this->annulments($class);
        $scoresByEnrollment = $regime === null ? [] : $this->scoresByEnrollment($regime);

        return [
            'unit' => [
                'ulid' => $class->ulid,
                'name' => $class->subject->name,
                'code' => $class->subject->code,
                'label' => $class->label,
                'year_label' => $class->academicYear->label,
                'institution_name' => $class->academicYear->institution_name,
            ],
            'regime' => $regime === null ? null : $this->regimeProps($regime),
            'hasRecords' => $this->records->existFor($class),
            'students' => $enrollments->map(fn (Enrollment $enrollment) => [
                'enrollment' => $enrollment->ulid,
                'name' => $this->studentName($enrollment),
                'number' => $enrollment->student->identity?->school_number,
            ]),
            'annulled' => $annulled->values()->map(fn (Enrollment $enrollment) => [
                'enrollment' => $enrollment->ulid,
                'name' => $this->studentName($enrollment),
                'number' => $enrollment->student->identity?->school_number,
                'at' => $annulments->get($enrollment->id)?->created_at->toIso8601String(),
                'by' => $annulments->get($enrollment->id)?->recorder?->name,
            ]),
            'otherUnits' => $this->otherUnitProps($class),
            'corrections' => (object) $this->correctionProps($class, $enrollments->concat($annulled->values())),
            'scores' => (object) $enrollments
                ->mapWithKeys(fn (Enrollment $enrollment) => [$enrollment->ulid => (object) ($scoresByEnrollment[$enrollment->id] ?? [])])
                ->all(),
            'improvements' => (object) $enrollments
                ->filter(fn (Enrollment $enrollment) => $improvements->has($enrollment->id))
                ->mapWithKeys(fn (Enrollment $enrollment) => [$enrollment->ulid => [
                    'value' => $improvements[$enrollment->id]->value,
                    'justification' => $improvements[$enrollment->id]->justification,
                ]])
                ->all(),
            'exams' => (object) $enrollments
                ->mapWithKeys(fn (Enrollment $enrollment) => [$enrollment->ulid => $this->examProps($activeAttempts->get($enrollment->id, collect()))])
                ->all(),
            'annulledExams' => (object) $enrollments
                ->mapWithKeys(fn (Enrollment $enrollment) => [$enrollment->ulid => $this->examProps($examAttempts->get($enrollment->id, collect())
                    ->where('status', HigherEducationExamAttempt::STATUS_ANNULLED))])
                ->filter()
                ->all(),
            'unitHistory' => $this->unitHistory($class),
            'results' => $regime === null ? [] : $this->resultProps($class, $enrollments, $improvements),
            'improvementClosing' => $regime === null ? null : $this->improvementClosingProps($class, $enrollments),
            'revisions' => $this->revisionProps($class, $regime, $enrollments, $examAttempts),
            'history' => $this->historyProps($class, $regime, $enrollments),
            'canEdit' => $this->canEdit($class),
            // Na conclusão restrita corrige-se o que há, mas não se acrescentam estudantes nem grelhas.
            'creationClosed' => app(Entitlements::class)->accessState('higher_education') === AccessState::Concluding,
            'grids' => $this->gridProps($class),
        ];
    }

    /**
     * A revisão que o docente vê de cada célula: volta com cada alteração, e o servidor
     * recusa a que já não for a atual.
     *
     * @param  Collection<int, Enrollment>  $enrollments
     * @param  Collection<int|string, EloquentCollection<int, HigherEducationExamAttempt>>  $examAttempts
     * @return array<string, mixed>
     */
    private function revisionProps(SchoolClass $class, ?HigherEducationRegime $regime, Collection $enrollments, Collection $examAttempts): array
    {
        $scoreRevisions = $this->history->scoreRevisions($class);
        $improvementRevisions = $this->history->improvementRevisions($class);
        $examRevisions = $this->history->examRevisions($class);
        $components = $regime === null ? collect() : $regime->components;

        $scores = [];
        $improvements = [];
        $exams = [];
        foreach ($enrollments as $enrollment) {
            foreach ($components as $component) {
                $revision = $scoreRevisions[ScoreHistory::scoreKey($enrollment->id, $component->id)] ?? null;
                if ($revision !== null) {
                    $scores[$enrollment->ulid][$component->ulid] = $revision;
                }
            }
            if (isset($improvementRevisions[$enrollment->id])) {
                $improvements[$enrollment->ulid] = $improvementRevisions[$enrollment->id];
            }
            foreach ($examAttempts->get($enrollment->id, collect()) as $attempt) {
                if (isset($examRevisions[$attempt->id])) {
                    $exams[$attempt->ulid] = $examRevisions[$attempt->id];
                }
            }
        }

        return [
            'regime' => $regime?->revision,
            'scores' => (object) $scores,
            'improvements' => (object) $improvements,
            'exams' => (object) $exams,
        ];
    }

    /**
     * O histórico de cada prova por estudante, do mais recente para o mais antigo: o que
     * estava antes, o que ficou, a cotação nesse momento, quem e quando.
     *
     * @param  Collection<int, Enrollment>  $enrollments
     * @return array<string, mixed>
     */
    private function historyProps(SchoolClass $class, ?HigherEducationRegime $regime, Collection $enrollments): array
    {
        $componentUlids = ($regime === null ? collect() : $regime->components)->pluck('ulid', 'id');
        $enrollmentUlids = $enrollments->pluck('ulid', 'id');
        $scores = [];
        $improvements = [];

        HigherEducationScoreEvent::query()
            ->where('class_id', $class->id)
            ->whereIn('subject', [HigherEducationScoreEvent::SUBJECT_SCORE, HigherEducationScoreEvent::SUBJECT_IMPROVEMENT])
            ->with('recorder:id,name')
            ->orderByDesc('id')
            ->get()
            ->each(function (HigherEducationScoreEvent $event) use ($componentUlids, $enrollmentUlids, &$scores, &$improvements): void {
                $enrollment = $enrollmentUlids->get($event->enrollment_id);
                if ($enrollment === null) {
                    return;
                }
                $entry = [
                    'action' => $event->action,
                    'previous_status' => $event->previous_status,
                    'previous_value' => $event->previous_value,
                    'previous_portfolio_points' => $event->previous_portfolio_points,
                    'new_status' => $event->new_status,
                    'new_value' => $event->new_value,
                    'new_portfolio_points' => $event->new_portfolio_points,
                    'max_score' => $event->max_score,
                    'justification' => $event->justification,
                    // Só a confirmação de uma grelha grava uma razão numa classificação de prova.
                    'from_grid' => $event->subject === HigherEducationScoreEvent::SUBJECT_SCORE && $event->reason !== null,
                    'by' => $event->recorder?->name,
                    'at' => $event->created_at->toIso8601String(),
                ];
                if ($event->subject === HigherEducationScoreEvent::SUBJECT_IMPROVEMENT) {
                    $improvements[$enrollment][] = $entry;

                    return;
                }
                $component = $componentUlids->get((int) $event->component_id);
                if ($component !== null) {
                    $scores[$enrollment][$component][] = $entry;
                }
            });

        return ['scores' => (object) $scores, 'improvements' => (object) $improvements];
    }

    /**
     * As retificações de cada estudante, da mais recente para a mais antiga, com o valor anterior.
     *
     * @param  Collection<int, Enrollment>  $enrollments
     * @return array<string, list<array<string, mixed>>>
     */
    private function correctionProps(SchoolClass $class, Collection $enrollments): array
    {
        $enrollmentUlids = $enrollments->pluck('ulid', 'id');
        $byEnrollment = [];
        HigherEducationCorrection::query()->where('class_id', $class->id)->where('kind', HigherEducationCorrection::KIND_STUDENT)
            ->with('recorder:id,name')->orderByDesc('id')->get()
            ->each(function (HigherEducationCorrection $correction) use ($enrollmentUlids, &$byEnrollment): void {
                $enrollment = $enrollmentUlids->get($correction->enrollment_id);
                if ($enrollment === null) {
                    return;
                }
                $byEnrollment[$enrollment][] = [
                    'previous' => $correction->previous,
                    'new' => $correction->new,
                    'by' => $correction->recorder?->name,
                    'at' => $correction->created_at->toIso8601String(),
                ];
            });

        return $byEnrollment;
    }

    /** @return list<array<string, mixed>> */
    private function unitHistory(SchoolClass $class): array
    {
        return array_values(HigherEducationCorrection::query()->where('class_id', $class->id)->where('kind', HigherEducationCorrection::KIND_UNIT)
            ->with('recorder:id,name')->orderByDesc('id')->get()
            ->map(fn (HigherEducationCorrection $correction): array => [
                'previous' => $correction->previous,
                'by' => $correction->recorder?->name,
                'at' => $correction->created_at->toIso8601String(),
            ])->all());
    }

    /**
     * Quando e por quem foi anulada cada inscrição: a anulação mais recente de cada uma, numa só consulta.
     *
     * @return Collection<int|string, HigherEducationCorrection> Por enrollment_id.
     */
    private function annulments(SchoolClass $class): Collection
    {
        return HigherEducationCorrection::query()->where('class_id', $class->id)->where('kind', HigherEducationCorrection::KIND_ENROLLMENT)
            ->with('recorder:id,name')->orderBy('id')->get()->keyBy('enrollment_id')->toBase();
    }

    /**
     * As outras unidades curriculares em que este docente escreve: o destino de uma inscrição feita na
     * unidade errada.
     *
     * @return list<array{ulid: string, name: string}>
     */
    private function otherUnitProps(SchoolClass $class): array
    {
        $teacher = Auth::user();
        if ($teacher === null) {
            return [];
        }

        return array_values(SchoolClass::query()->writtenBy($teacher)->whereKeyNot($class->getKey())
            ->whereIn('academic_year_id', AcademicYear::query()->forHigherEducation()->select('academic_years.id'))
            ->notArchived()->with(['subject', 'academicYear'])->get()
            ->filter(fn (SchoolClass $other): bool => $this->normalizer->nameKey($other->academicYear->institution_name) === $this->normalizer->nameKey($class->academicYear->institution_name))
            ->map(fn (SchoolClass $other): array => ['ulid' => $other->ulid, 'name' => "{$other->subject->name} · {$other->label} · {$other->academicYear->label}"])
            ->sortBy('name')->values()->all());
    }

    /**
     * As grelhas de correção já criadas, por prova ou por época: para «Abrir grelha» em vez de «Criar».
     *
     * @return list<array{ulid: string, component: string|null, season: string|null, confirmed_at: string|null}>
     */
    private function gridProps(SchoolClass $class): array
    {
        return array_values(HigherEducationGrid::query()->where('class_id', $class->id)->with('component')->orderBy('id')->get()
            ->map(fn (HigherEducationGrid $grid): array => [
                'ulid' => $grid->ulid,
                'component' => $grid->component?->ulid,
                'season' => $grid->season,
                'confirmed_at' => $grid->confirmed_at?->toIso8601String(),
            ])->all());
    }

    private function canEdit(SchoolClass $class): bool
    {
        // Só para consulta (fim da experimentação, suspensão): não se oferece o que o servidor recusa.
        return Gate::allows('manageAssessmentMoments', $class) && app(Entitlements::class)->allows('higher_education');
    }

    private function studentName(Enrollment $enrollment): string
    {
        $identity = $enrollment->student->identity;

        return $identity === null ? '' : $identity->display_name;
    }

    /**
     * @return array<string, mixed>
     */
    private function regimeProps(HigherEducationRegime $regime): array
    {
        return [
            'revision' => $regime->revision,
            'global_minimum' => $regime->global_minimum,
            'improvement_max' => $regime->improvement_max,
            'exam_minimum' => $regime->exam_minimum,
            'exam_max_score' => $regime->exam_max_score,
            'portfolio_cap' => $regime->portfolio_cap,
            'criteria' => $regime->criteria ?? [],
            'components' => $regime->components->map(fn (HigherEducationComponent $component) => [
                'ulid' => $component->ulid,
                'label' => $component->label,
                'weight' => $component->weight,
                'minimum_value' => $component->minimum_value,
                'minimum_base' => $component->minimum_base,
                'max_score' => $component->max_score,
                'allows_portfolio' => $component->allows_portfolio,
            ]),
        ];
    }

    /**
     * As classificações lançadas, por inscrição e depois pelo ulid da prova.
     *
     * @return array<int, array<string, array<string, mixed>>>
     */
    private function scoresByEnrollment(HigherEducationRegime $regime): array
    {
        $scoresByEnrollment = [];
        foreach ($regime->components as $component) {
            foreach ($component->scores as $score) {
                $scoresByEnrollment[$score->enrollment_id][$component->ulid] = [
                    'score' => $score->score,
                    'status' => $score->status,
                    'portfolio_points' => $score->portfolio_points,
                    'from_grid' => $score->raw_points !== null,
                ];
            }
        }

        return $scoresByEnrollment;
    }

    /**
     * @param  Collection<int, HigherEducationExamAttempt>  $attempts
     * @return list<array<string, mixed>>
     */
    private function examProps(Collection $attempts): array
    {
        return array_values($attempts->map(fn (HigherEducationExamAttempt $attempt) => [
            'ulid' => $attempt->ulid,
            'season' => $attempt->season,
            'taken_on' => $attempt->taken_on?->toDateString(),
            'score' => $attempt->score,
            'status' => $attempt->status,
        ])->all());
    }

    /**
     * @param  Collection<int, Enrollment>  $enrollments
     * @param  Collection<int|string, HigherEducationImprovement>  $improvements
     * @return list<array<string, mixed>>
     */
    private function resultProps(SchoolClass $class, Collection $enrollments, Collection $improvements): array
    {
        $results = $this->results->forClass($class);
        $decisions = $this->results->examDecisions($class);

        return array_values($enrollments->map(function (Enrollment $enrollment) use ($class, $results, $improvements, $decisions): array {
            $result = $results[$enrollment->id];
            $decision = $decisions[$enrollment->id] ?? null;

            return [
                'enrollment' => $enrollment->ulid,
                'name' => $this->studentName($enrollment),
                'number' => $enrollment->student->identity?->school_number,
                'components' => $result->components,
                'average' => $result->average,
                'improvement' => $improvements->get($enrollment->id)?->value,
                'improvement_state' => $result->improvementState,
                'improvement_applied' => $result->improvementApplied,
                'adjusted' => $result->adjusted,
                'periodic_state' => $result->periodicState,
                'reasons' => $result->reasons,
                'periodic_final' => $result->periodicFinal,
                'exam_attempts' => $result->examAttempts,
                'exam_state' => $result->examState,
                'considered_attempt' => $result->consideredAttempt,
                'exam_decision' => $decision === null ? null : [
                    'attempt' => $result->consideredAttempt,
                    'reason' => $decision->reason,
                    'by' => $decision->recorder?->name,
                    'at' => $decision->created_at->toIso8601String(),
                    'revision' => $decision->id,
                    'in_force' => $result->consideredAttempt !== null,
                    // Decidida antes de uma tentativa nova ou corrigida: já não se aplica, decide-se de novo.
                    'stale' => $this->results->examDecisionIsStale($class, $decision),
                ],
                'simulated_final' => $result->simulatedFinal,
                'conclusion' => $this->conclusion($result),
            ];
        })->all());
    }

    /**
     * Concluído, provisório ou sem informação suficiente: um resultado que ainda pode mudar por
     * uma decisão pedagógica pendente nunca se apresenta como definitivo.
     */
    private function conclusion(StudentResult $result): string
    {
        return match (true) {
            $result->improvementState === 'awaiting_scores' => 'insufficient',
            $result->improvementState === 'pending' => 'provisional',
            $result->examState === 'teacher_decision' => 'provisional',
            $result->examState === 'pending' => 'exam_pending',
            $result->simulatedFinal !== null => 'concluded',
            default => 'not_approved',
        };
    }

    /**
     * Números para «Concluir o registo de melhorias», antes de o docente confirmar.
     *
     * @param  Collection<int, Enrollment>  $enrollments
     * @return array<string, mixed>
     */
    private function improvementClosingProps(SchoolClass $class, Collection $enrollments): array
    {
        $results = $this->results->forClass($class);
        $counts = ['assigned' => 0, 'zero' => 0, 'pending' => 0, 'not_applicable' => 0, 'awaiting_scores' => 0];
        $pending = [];
        $pendingBelowThreshold = 0;
        foreach ($enrollments as $enrollment) {
            if ($enrollment->status !== EnrollmentStatus::Active) {
                continue;
            }
            $result = $results[$enrollment->id] ?? null;
            $state = $result->improvementState ?? 'awaiting_scores';
            if (! array_key_exists($state, $counts)) {
                continue;
            }
            $counts[$state]++;
            if ($state === 'pending') {
                $pending[] = $enrollment->ulid;
                // Sem acréscimo, quem está abaixo do limiar fica abaixo dele e segue para exame.
                $pendingBelowThreshold += $result?->periodicState === 'open_below_global' ? 1 : 0;
            }
        }

        return [
            'counts' => $counts,
            'pending' => $pending,
            'pending_below_threshold' => $pendingBelowThreshold,
            'fingerprint' => $this->results->improvementClosingFingerprint($class),
        ];
    }
}
