<?php

namespace App\Services\HigherEducation;

use App\Domain\HigherEducation\ComponentInput;
use App\Domain\HigherEducation\ExamAttemptInput;
use App\Domain\HigherEducation\HigherEducationCalculator;
use App\Domain\HigherEducation\RegimeInput;
use App\Domain\HigherEducation\ScoreInput;
use App\Domain\HigherEducation\StudentInput;
use App\Models\Enrollment;
use App\Models\HigherEducationComponent;
use App\Models\HigherEducationExamAttempt;
use App\Models\HigherEducationImprovement;
use App\Models\HigherEducationRegime;
use App\Models\HigherEducationScoreEvent;
use App\Models\SchoolClass;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * As props da página de uma unidade curricular: regime, alunos, classificações,
 * melhorias, exames e os resultados simulados pelo motor. O servidor é a fonte
 * de todos os valores mostrados; a página não calcula nada.
 */
class HigherEducationUnitView
{
    public function __construct(
        private readonly HigherEducationCalculator $calculator,
        private readonly ClassificationRecords $records,
        private readonly ScoreHistory $history,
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
        $enrollments = $class->enrollments
            ->sortBy(fn (Enrollment $enrollment) => $this->studentName($enrollment))
            ->values();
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
                ->mapWithKeys(fn (Enrollment $enrollment) => [$enrollment->ulid => $this->examProps($examAttempts->get($enrollment->id, collect()))])
                ->all(),
            'results' => $regime === null ? [] : $this->resultProps($regime, $enrollments, $improvements, $examAttempts),
            'revisions' => $this->revisionProps($class, $regime, $enrollments, $examAttempts),
            'history' => $this->historyProps($class, $regime, $enrollments),
            'canEdit' => $this->canEdit($class),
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

    private function canEdit(SchoolClass $class): bool
    {
        return Gate::allows('manageAssessmentMoments', $class);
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
     * @param  Collection<int|string, EloquentCollection<int, HigherEducationExamAttempt>>  $examAttempts
     * @return list<array<string, mixed>>
     */
    private function resultProps(HigherEducationRegime $regime, Collection $enrollments, Collection $improvements, Collection $examAttempts): array
    {
        $regimeInput = new RegimeInput(
            $regime->global_minimum,
            $regime->exam_minimum,
            $regime->exam_max_score,
            array_values($regime->components->map(fn (HigherEducationComponent $component) => new ComponentInput(
                $component->ulid,
                $component->label,
                $component->weight,
                $component->minimum_value,
                $component->minimum_base,
                $component->max_score,
            ))->all()),
        );

        return array_values($enrollments->map(function (Enrollment $enrollment) use ($regime, $regimeInput, $improvements, $examAttempts): array {
            $improvementValue = $improvements->get($enrollment->id)?->value;
            $result = $this->calculator->calculate($regimeInput, new StudentInput(
                $this->scoreInputs($regime, $enrollment),
                $improvementValue,
                array_values($examAttempts->get($enrollment->id, collect())
                    ->map(fn (HigherEducationExamAttempt $attempt) => new ExamAttemptInput($attempt->ulid, $attempt->season, $attempt->score, $attempt->status))
                    ->all()),
            ));

            return [
                'enrollment' => $enrollment->ulid,
                'name' => $this->studentName($enrollment),
                'number' => $enrollment->student->identity?->school_number,
                'components' => $result->components,
                'average' => $result->average,
                'improvement' => $improvementValue,
                'adjusted' => $result->adjusted,
                'periodic_state' => $result->periodicState,
                'reasons' => $result->reasons,
                'periodic_final' => $result->periodicFinal,
                'exam_attempts' => $result->examAttempts,
                'exam_state' => $result->examState,
                'simulated_final' => $result->simulatedFinal,
            ];
        })->all());
    }

    /**
     * @return array<string, ScoreInput>
     */
    private function scoreInputs(HigherEducationRegime $regime, Enrollment $enrollment): array
    {
        $scoreInputs = [];
        foreach ($regime->components as $component) {
            $record = $component->scores->first(fn ($score) => $score->enrollment_id === $enrollment->id);
            $scoreInputs[$component->ulid] = $record === null
                ? new ScoreInput(null, 'recorded')
                : new ScoreInput($record->score, $record->status);
        }

        return $scoreInputs;
    }
}
