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
            'canEdit' => $this->canEdit($class),
        ];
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
