<?php

namespace App\Http\Controllers;

use App\Domain\HigherEducation\ComponentInput;
use App\Domain\HigherEducation\ExamAttemptInput;
use App\Domain\HigherEducation\HigherEducationCalculator;
use App\Domain\HigherEducation\RegimeInput;
use App\Domain\HigherEducation\ScoreInput;
use App\Domain\HigherEducation\StudentInput;
use App\Http\Requests\HigherEducation\SaveClassificationsRequest;
use App\Http\Requests\HigherEducation\SaveExamRequest;
use App\Http\Requests\HigherEducation\SaveRegimeRequest;
use App\Http\Requests\HigherEducation\StoreStudentRequest;
use App\Http\Requests\HigherEducation\StoreUnitRequest;
use App\Http\Requests\HigherEducation\StoreYearRequest;
use App\Models\AcademicYear;
use App\Models\AcademicYearStatus;
use App\Models\EducationLevel;
use App\Models\Enrollment;
use App\Models\HigherEducationComponentScore;
use App\Models\HigherEducationExamAttempt;
use App\Models\HigherEducationImprovement;
use App\Models\HigherEducationRegime;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Services\ClassService;
use App\Services\StudentEnrollmentService;
use App\Services\SubjectCodeGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class HigherEducationController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('higher-education/Index', [
            'years' => AcademicYear::query()->where('education_level', EducationLevel::Higher)->with(['classes' => fn ($query) => $query->whereHas('teachers', fn ($teachers) => $teachers->whereKey($request->user()?->getKey()))->with('subject')])->orderByDesc('starts_on')->get()->map(fn (AcademicYear $year) => [
                'ulid' => $year->ulid, 'label' => $year->label, 'starts_on' => $year->starts_on->toDateString(), 'ends_on' => $year->ends_on->toDateString(), 'institution_name' => $year->institution_name,
                'units' => $year->classes->map(fn (SchoolClass $class) => ['ulid' => $class->ulid, 'name' => $class->subject->name, 'code' => $class->subject->code, 'label' => $class->label, 'students_count' => $class->enrollments()->count(), 'has_regime' => HigherEducationRegime::query()->where('class_id', $class->id)->exists()]),
            ]),
            'subjects' => Subject::query()->orderBy('name')->get(['ulid', 'name', 'code']),
            'canCreate' => Gate::allows('create', AcademicYear::class) && Gate::allows('create', SchoolClass::class),
        ]);
    }

    public function storeYear(StoreYearRequest $request): RedirectResponse
    {
        Gate::authorize('create', AcademicYear::class);
        AcademicYear::create([...$request->validated(), 'education_level' => EducationLevel::Higher, 'country_code' => 'PT', 'status' => AcademicYear::query()->exists() ? AcademicYearStatus::Draft : AcademicYearStatus::Active]);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Ano letivo do ensino superior criado.')]);

        return to_route('higher-education.index');
    }

    public function storeUnit(StoreUnitRequest $request, ClassService $classes, SubjectCodeGenerator $codes): RedirectResponse
    {
        Gate::authorize('create', SchoolClass::class);
        $year = AcademicYear::query()->where('ulid', $request->validated('academic_year'))->where('education_level', EducationLevel::Higher)->firstOrFail();
        $code = $request->validated('code');
        $subject = filled($code) ? Subject::query()->where('code', $code)->first() : null;
        if ($subject === null) {
            Gate::authorize('create', Subject::class);
            $subject = Subject::create(['name' => $request->validated('name'), 'code' => filled($code) ? $code : $codes->for($request->validated('name'), null)]);
        }
        $class = $classes->create(['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'grade_level' => null, 'assessment_profile_version_id' => null, 'label' => $request->validated('label'), 'status' => 'preparation'], $request->user());

        return to_route('higher-education.units.show', $class);
    }

    public function show(Request $request, SchoolClass $class, HigherEducationCalculator $calculator): Response
    {
        $this->authorizeHigherClass($class, 'view');
        $class->load(['academicYear', 'subject', 'enrollments.student.identity']);
        $regime = HigherEducationRegime::query()->where('class_id', $class->id)->with('components.scores')->first();
        $improvements = HigherEducationImprovement::query()->where('class_id', $class->id)->get()->keyBy('enrollment_id');
        $exams = HigherEducationExamAttempt::query()->where('class_id', $class->id)->orderBy('id')->get()->groupBy('enrollment_id');
        $enrollments = $class->enrollments->sortBy(fn (Enrollment $enrollment) => $enrollment->student->identity?->display_name ?? '')->values();
        $scores = [];
        if ($regime) {
            foreach ($regime->components as $component) {
                foreach ($component->scores as $score) {
                    $scores[$score->enrollment_id][$component->ulid] = ['score' => $score->score, 'status' => $score->status, 'portfolio_points' => $score->portfolio_points];
                }
            }
        }
        $results = $regime ? $enrollments->map(function (Enrollment $enrollment) use ($regime, $improvements, $exams, $calculator) {
            $scoreInputs = [];
            foreach ($regime->components as $component) {
                $record = $component->scores->firstWhere('enrollment_id', $enrollment->id);
                $scoreInputs[$component->ulid] = new ScoreInput($record?->score, $record?->status ?? 'recorded');
            }
            $result = $calculator->calculate(new RegimeInput($regime->global_minimum, $regime->exam_minimum, $regime->exam_max_score, $regime->components->map(fn ($component) => new ComponentInput($component->ulid, $component->label, $component->weight, $component->minimum_value, $component->minimum_base, $component->max_score))->all()), new StudentInput($scoreInputs, $improvements->get($enrollment->id)?->value, $exams->get($enrollment->id, collect())->map(fn ($attempt) => new ExamAttemptInput($attempt->ulid, $attempt->season, $attempt->score, $attempt->status))->all()));

            return ['enrollment' => $enrollment->ulid, 'name' => $enrollment->student->identity?->display_name ?? '', 'number' => $enrollment->student->identity?->school_number, 'components' => $result->components, 'average' => $result->average, 'improvement' => $improvements->get($enrollment->id)?->value, 'adjusted' => $result->adjusted, 'periodic_state' => $result->periodicState, 'reasons' => $result->reasons, 'periodic_final' => $result->periodicFinal, 'exam_attempts' => $result->examAttempts, 'exam_state' => $result->examState, 'simulated_final' => $result->simulatedFinal];
        })->all() : [];
        $hasRecords = $this->hasRecords($class);

        return Inertia::render('higher-education/Unit', [
            'unit' => ['ulid' => $class->ulid, 'name' => $class->subject->name, 'code' => $class->subject->code, 'label' => $class->label, 'year_label' => $class->academicYear->label, 'institution_name' => $class->academicYear->institution_name],
            'regime' => $regime ? ['global_minimum' => $regime->global_minimum, 'improvement_max' => $regime->improvement_max, 'exam_minimum' => $regime->exam_minimum, 'exam_max_score' => $regime->exam_max_score, 'portfolio_cap' => $regime->portfolio_cap, 'criteria' => $regime->criteria ?? [], 'components' => $regime->components->map(fn ($component) => ['ulid' => $component->ulid, 'label' => $component->label, 'weight' => $component->weight, 'minimum_value' => $component->minimum_value, 'minimum_base' => $component->minimum_base, 'max_score' => $component->max_score, 'allows_portfolio' => $component->allows_portfolio])] : null,
            'hasRecords' => $hasRecords,
            'students' => $enrollments->map(fn (Enrollment $enrollment) => ['enrollment' => $enrollment->ulid, 'name' => $enrollment->student->identity?->display_name ?? '', 'number' => $enrollment->student->identity?->school_number]),
            'scores' => (object) $enrollments->mapWithKeys(fn (Enrollment $enrollment) => [$enrollment->ulid => (object) ($scores[$enrollment->id] ?? [])])->all(),
            'improvements' => (object) $enrollments->filter(fn ($enrollment) => $improvements->has($enrollment->id))->mapWithKeys(fn ($enrollment) => [$enrollment->ulid => ['value' => $improvements[$enrollment->id]->value, 'justification' => $improvements[$enrollment->id]->justification]])->all(),
            'exams' => (object) $enrollments->mapWithKeys(fn ($enrollment) => [$enrollment->ulid => $exams->get($enrollment->id, collect())->map(fn ($attempt) => ['ulid' => $attempt->ulid, 'season' => $attempt->season, 'taken_on' => $attempt->taken_on?->toDateString(), 'score' => $attempt->score, 'status' => $attempt->status])->all()])->all(),
            'results' => $results, 'canEdit' => Gate::allows('manageAssessmentMoments', $class),
        ]);
    }

    public function saveRegime(SaveRegimeRequest $request, SchoolClass $class): RedirectResponse
    {
        $this->authorizeHigherClass($class, 'manageAssessmentMoments');
        $this->persistRegime($class, $request->validated());

        return back();
    }

    public function applyTemplate(Request $request, SchoolClass $class): RedirectResponse
    {
        $this->authorizeHigherClass($class, 'manageAssessmentMoments');
        if ($this->hasRecords($class)) {
            throw ValidationException::withMessages(['components' => __('Não é possível alterar a estrutura porque já existem classificações registadas.')]);
        } $this->persistRegime($class, ['global_minimum' => '9.50', 'improvement_max' => '1.50', 'exam_minimum' => '9.50', 'exam_max_score' => '20.00', 'portfolio_cap' => '5.00', 'criteria' => [], 'components' => [['label' => 'PE1', 'weight' => '50.00', 'minimum_value' => '8.00', 'minimum_base' => '20.00', 'max_score' => '20.00', 'allows_portfolio' => true], ['label' => 'PE2', 'weight' => '50.00', 'minimum_value' => '8.00', 'minimum_base' => '20.00', 'max_score' => '20.00', 'allows_portfolio' => true]]]);

        return back();
    }

    public function storeStudent(StoreStudentRequest $request, SchoolClass $class, StudentEnrollmentService $service): RedirectResponse
    {
        $this->authorizeHigherClass($class, 'manageAssessmentMoments');
        $service->enrollNew($class, ['name' => $request->validated('name'), 'school_number' => $request->validated('number')]);

        return back();
    }

    public function saveClassifications(SaveClassificationsRequest $request, SchoolClass $class): RedirectResponse
    {
        $this->authorizeHigherClass($class, 'manageAssessmentMoments');
        $regime = HigherEducationRegime::query()->where('class_id', $class->id)->firstOrFail();
        DB::transaction(function () use ($request, $class, $regime): void {
            foreach ($request->validated('scores', []) as $row) {
                $enrollment = $class->enrollments()->where('ulid', $row['enrollment'])->firstOrFail();
                $component = $regime->components()->where('ulid', $row['component'])->firstOrFail();
                $score = $row['score'] ?? null;
                $portfolio = $row['portfolio_points'] ?? null;
                if ($row['status'] === 'absent' && $score !== null) {
                    throw ValidationException::withMessages(['scores' => __('Uma falta não pode ter classificação.')]);
                }
                if ($score !== null && bccomp((string) $score, $component->max_score, 2) > 0) {
                    throw ValidationException::withMessages(['scores' => __('A classificação excede a cotação máxima da prova.')]);
                }
                if ($portfolio !== null && (! $component->allows_portfolio || $regime->portfolio_cap === null || bccomp((string) $portfolio, $regime->portfolio_cap, 2) > 0 || ($score !== null && bccomp((string) $portfolio, (string) $score, 2) > 0))) {
                    throw ValidationException::withMessages(['scores' => __('Os pontos de carteira não são válidos para esta prova.')]);
                }
                if ($row['status'] === 'recorded' && $score === null) {
                    HigherEducationComponentScore::query()->where(['component_id' => $component->id, 'enrollment_id' => $enrollment->id])->delete();

                    continue;
                }
                HigherEducationComponentScore::updateOrCreate(['component_id' => $component->id, 'enrollment_id' => $enrollment->id], ['score' => $score, 'status' => $row['status'], 'portfolio_points' => $portfolio, 'recorded_by' => $request->user()->id]);
            }
            foreach ($request->validated('improvements', []) as $row) {
                $enrollment = $class->enrollments()->where('ulid', $row['enrollment'])->firstOrFail();
                $value = $row['value'] ?? null;
                if ($value === null) {
                    HigherEducationImprovement::query()->where('enrollment_id', $enrollment->id)->delete();

                    continue;
                } if (bccomp((string) $value, $regime->improvement_max, 2) > 0 || blank($row['justification'] ?? null)) {
                    throw ValidationException::withMessages(['improvements' => __('A melhoria exige justificação e não pode exceder o máximo definido.')]);
                } HigherEducationImprovement::updateOrCreate(['enrollment_id' => $enrollment->id], ['class_id' => $class->id, 'value' => $value, 'justification' => $row['justification'], 'recorded_by' => $request->user()->id]);
            }
        });

        return back();
    }

    public function storeExam(SaveExamRequest $request, SchoolClass $class): RedirectResponse
    {
        $this->authorizeHigherClass($class, 'manageAssessmentMoments');
        $enrollment = $class->enrollments()->where('ulid', $request->validated('enrollment'))->firstOrFail();
        $this->validateExam($class, $request->validated());
        HigherEducationExamAttempt::create([...$request->safe()->except('enrollment'), 'enrollment_id' => $enrollment->id, 'class_id' => $class->id, 'recorded_by' => $request->user()->id]);

        return back();
    }

    public function updateExam(SaveExamRequest $request, HigherEducationExamAttempt $attempt): RedirectResponse
    {
        $class = SchoolClass::query()->findOrFail($attempt->class_id);
        $this->authorizeHigherClass($class, 'manageAssessmentMoments');
        $this->validateExam($class, $request->validated());
        $attempt->update([...$request->safe()->except('enrollment'), 'recorded_by' => $request->user()->id]);

        return back();
    }

    private function authorizeHigherClass(SchoolClass $class, string $ability): void
    {
        abort_unless($class->academicYear()->where('education_level', EducationLevel::Higher)->exists(), 404);
        Gate::authorize($ability, $class);
    }

    private function hasRecords(SchoolClass $class): bool
    {
        return HigherEducationComponentScore::query()->whereHas('component.regime', fn ($query) => $query->where('class_id', $class->id))->exists() || HigherEducationImprovement::query()->where('class_id', $class->id)->exists() || HigherEducationExamAttempt::query()->where('class_id', $class->id)->exists();
    }

    private function persistRegime(SchoolClass $class, array $data): void
    {
        DB::transaction(function () use ($class, $data): void {
            $regime = HigherEducationRegime::firstOrCreate(['class_id' => $class->id]);
            if ($this->hasRecords($class)) {
                $existing = $regime->components()->orderBy('position')->get();
                $incoming = collect($data['components']);
                $regimeChanged = collect(['global_minimum', 'improvement_max', 'exam_minimum', 'exam_max_score', 'portfolio_cap'])->contains(function (string $field) use ($regime, $data): bool {
                    $stored = $regime->{$field};
                    $submitted = $data[$field] ?? null;

                    return $stored === null || $submitted === null ? $stored !== $submitted : bccomp((string) $submitted, (string) $stored, 2) !== 0;
                });
                if ($regimeChanged || $existing->count() !== $incoming->count() || $existing->values()->contains(function ($component, $index) use ($incoming): bool {
                    $minimum = $incoming[$index]['minimum_value'] ?? null;
                    $minimumChanged = $component->minimum_value === null || $minimum === null ? $component->minimum_value !== $minimum : bccomp((string) $minimum, $component->minimum_value, 2) !== 0;

                    return ($incoming[$index]['ulid'] ?? null) !== $component->ulid || bccomp((string) $incoming[$index]['weight'], $component->weight, 2) !== 0 || $minimumChanged || bccomp((string) $incoming[$index]['minimum_base'], $component->minimum_base, 2) !== 0 || bccomp((string) $incoming[$index]['max_score'], $component->max_score, 2) !== 0 || (bool) $incoming[$index]['allows_portfolio'] !== $component->allows_portfolio;
                })) {
                    throw ValidationException::withMessages(['components' => __('Já existem classificações: só pode alterar designações e critérios pedagógicos.')]);
                }
            }
            $regime->update(collect($data)->except('components')->all());
            $kept = [];
            foreach ($data['components'] as $position => $componentData) {
                $component = isset($componentData['ulid']) ? $regime->components()->where('ulid', $componentData['ulid'])->first() : null;
                $attributes = [...collect($componentData)->except('ulid')->all(), 'position' => $position + 1];
                if ($component) {
                    $component->update($attributes);
                } else {
                    $component = $regime->components()->create($attributes);
                } $kept[] = $component->id;
            } $regime->components()->whereNotIn('id', $kept)->delete();
        });
    }

    private function validateExam(SchoolClass $class, array $data): void
    {
        $regime = HigherEducationRegime::query()->where('class_id', $class->id)->firstOrFail();
        if (($data['status'] ?? null) === 'absent' && ($data['score'] ?? null) !== null) {
            throw ValidationException::withMessages(['score' => __('Uma falta não pode ter classificação.')]);
        } if (($data['score'] ?? null) !== null && bccomp((string) $data['score'], $regime->exam_max_score, 2) > 0) {
            throw ValidationException::withMessages(['score' => __('A classificação excede a cotação máxima do exame.')]);
        }
    }
}
