<?php

namespace App\Http\Controllers;

use App\Actions\HigherEducation\AnnulHigherEducationEnrollment;
use App\Actions\HigherEducation\ConcludeImprovementRecords;
use App\Actions\HigherEducation\CorrectHigherEducationStudent;
use App\Actions\HigherEducation\RecordConsideredExamAttempt;
use App\Actions\HigherEducation\SaveHigherEducationClassifications;
use App\Actions\HigherEducation\SaveHigherEducationExamAttempt;
use App\Actions\HigherEducation\SaveHigherEducationRegime;
use App\Actions\HigherEducation\UpdateHigherEducationUnit;
use App\Domain\HigherEducation\RegimeTemplate;
use App\Http\Requests\HigherEducation\SaveClassificationsRequest;
use App\Http\Requests\HigherEducation\SaveExamRequest;
use App\Http\Requests\HigherEducation\SaveRegimeRequest;
use App\Http\Requests\HigherEducation\StoreStudentRequest;
use App\Http\Requests\HigherEducation\StoreUnitRequest;
use App\Http\Requests\HigherEducation\StoreYearRequest;
use App\Http\Requests\HigherEducation\UpdateUnitRequest;
use App\Models\AcademicYear;
use App\Models\AcademicYearStatus;
use App\Models\EducationLevel;
use App\Models\HigherEducationExamAttempt;
use App\Models\HigherEducationRegime;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Services\ClassService;
use App\Services\HigherEducation\HigherEducationUnitView;
use App\Services\HigherEducation\HigherEducationYearsOverview;
use App\Services\HigherEducation\StudentList\ClassifiedRow;
use App\Services\HigherEducation\StudentList\EnrollmentAction;
use App\Services\HigherEducation\StudentList\RowCategory;
use App\Services\HigherEducation\StudentList\StudentListImport;
use App\Services\HigherEducation\StudentList\StudentListNormalizer;
use App\Services\HigherEducation\UnitIdentity;
use App\Services\StudentEnrollmentService;
use App\Services\SubjectCodeGenerator;
use App\Support\HigherEducation\CreationRights;
use App\Support\HigherEducation\InstitutionKey;
use App\Support\Navigation\HigherEducationContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class HigherEducationController extends Controller
{
    public function index(Request $request, HigherEducationYearsOverview $overview, HigherEducationContext $context): Response
    {
        $years = $overview->for($request->user());

        // «Unidades curriculares» é a vista do ano SELECIONADO: só esse ano, e não todos.
        if ($request->query('vista') === 'unidades') {
            $selected = $context->resolve($request, $context->years($request))['year'];

            if ($selected !== null) {
                $years = array_values(array_filter($years, fn (array $year): bool => $year['ulid'] === $selected->ulid));
            }
        }

        return Inertia::render('higher-education/Index', [
            'years' => $years,
            'subjects' => Subject::query()->orderBy('name')->get(['ulid', 'name', 'code']),
            'canCreate' => CreationRights::for($request->user()),
            // Os valores com que abre «Novo ano letivo»: só sugestões, que a docente confirma ou muda.
            'yearSuggestion' => $this->yearSuggestion($context->years($request)),
            // O painel (`/superior`) e as duas vistas do menu: «Unidades curriculares» e «Anos letivos».
            'view' => match ($request->query('vista')) {
                'unidades' => 'unidades',
                'anos' => 'anos',
                default => 'painel',
            },
        ]);
    }

    /**
     * O ano letivo EM CURSO (o mesmo corte do ano da escola: a partir de julho, o ano que começa em
     * setembro), de 1 de setembro a 31 de agosto, para a instituição do ano mais recente (a mesma
     * docente, o mesmo contexto). Só quando esse ano ainda não existe para essa instituição (a
     * unicidade é designação + instituição); noutro caso não há sugestão, nunca um ano que não é o
     * em curso.
     *
     * Deriva dos anos do superior já lidos neste pedido (`HigherEducationContext::years()`, memorizados
     * e do mais recente para o mais antigo): nenhuma leitura nova de `academic_years` (M8).
     *
     * @param  Collection<int, AcademicYear>  $years
     * @return array{label: string, starts_on: string, ends_on: string, institution_name: string|null}|null
     */
    private function yearSuggestion(Collection $years): ?array
    {
        $today = now();
        $startYear = $today->month >= 7 ? $today->year : $today->year - 1;
        $label = $startYear.'/'.($startYear + 1);
        $institution = $years->first()?->institution_name;
        $institutionKey = InstitutionKey::forYear(EducationLevel::Higher, $institution);

        $exists = $years->contains(fn (AcademicYear $year): bool => $year->label === $label && $year->institution_key === $institutionKey);

        return $exists ? null : [
            'label' => $label,
            'starts_on' => "{$startYear}-09-01",
            'ends_on' => ($startYear + 1).'-08-31',
            'institution_name' => $institution,
        ];
    }

    public function storeYear(StoreYearRequest $request): RedirectResponse
    {
        Gate::authorize('create', AcademicYear::class);

        AcademicYear::create([
            ...$request->validated(),
            'education_level' => EducationLevel::Higher,
            'country_code' => 'PT',
            'status' => AcademicYear::query()->forHigherEducation()->exists() ? AcademicYearStatus::Draft : AcademicYearStatus::Active,
        ]);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Ano letivo do ensino superior criado.')]);

        return to_route('higher-education.index');
    }

    public function storeUnit(StoreUnitRequest $request, ClassService $classes, SubjectCodeGenerator $codes): RedirectResponse
    {
        Gate::authorize('create', SchoolClass::class);

        $year = AcademicYear::query()
            ->where('ulid', $request->validated('academic_year'))
            ->where('education_level', EducationLevel::Higher)
            ->firstOrFail();
        $this->refuseRepeatedUnit($year, $request);
        $subject = $this->findOrCreateSubject($request, $codes);

        $class = $classes->create([
            'academic_year_id' => $year->id,
            'subject_id' => $subject->id,
            'grade_level' => null,
            'assessment_profile_version_id' => null,
            'label' => $request->validated('label'),
            'status' => 'preparation',
        ], $request->user());

        return to_route('higher-education.units.show', $class);
    }

    public function show(SchoolClass $class, HigherEducationUnitView $view): Response
    {
        $this->authorizeHigherClass($class, 'view');

        return Inertia::render('higher-education/Unit', $view->propsFor($class));
    }

    public function update(UpdateUnitRequest $request, SchoolClass $class, UpdateHigherEducationUnit $update): RedirectResponse
    {
        $this->authorizeHigherClass($class, 'manageAssessmentMoments');
        $seen = $request->validate(['seen_name' => ['required', 'string'], 'seen_code' => ['nullable', 'string'], 'seen_label' => ['required', 'string']]);
        $update->execute($class, (string) $request->validated('name'), $request->validated('code'), (string) $request->validated('label'), [
            'name' => $seen['seen_name'], 'code' => (string) ($seen['seen_code'] ?? ''), 'label' => $seen['seen_label'],
        ], $request->user());
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Unidade curricular corrigida.')]);

        return back();
    }

    public function annulExam(Request $request, HigherEducationExamAttempt $attempt, SaveHigherEducationExamAttempt $exams): RedirectResponse
    {
        $class = $this->examClass($attempt);
        $exams->annul($class, $attempt, $this->revision($request), $request->user());
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Tentativa anulada. Pode repô-la.')]);

        return back();
    }

    public function restoreExam(Request $request, HigherEducationExamAttempt $attempt, SaveHigherEducationExamAttempt $exams): RedirectResponse
    {
        $class = $this->examClass($attempt);
        $exams->restore($class, $attempt, $this->revision($request), $request->user());
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Tentativa reposta.')]);

        return back();
    }

    private function examClass(HigherEducationExamAttempt $attempt): SchoolClass
    {
        $class = SchoolClass::query()->findOrFail($attempt->class_id);
        $this->authorizeHigherClass($class, 'manageAssessmentMoments');
        abort_unless($class->enrollments()->notAnnulled()->whereKey($attempt->enrollment_id)->exists(), 404);

        return $class;
    }

    private function revision(Request $request): ?int
    {
        $revision = $request->validate(['revision' => ['nullable', 'integer', 'min:1']])['revision'] ?? null;

        return $revision === null ? null : (int) $revision;
    }

    public function saveRegime(SaveRegimeRequest $request, SchoolClass $class, SaveHigherEducationRegime $saveRegime): RedirectResponse
    {
        $this->authorizeHigherClass($class, 'manageAssessmentMoments');
        $saveRegime->execute($class, $request->validated());

        return back();
    }

    public function applyTemplate(Request $request, SchoolClass $class, SaveHigherEducationRegime $saveRegime): RedirectResponse
    {
        $this->authorizeHigherClass($class, 'manageAssessmentMoments');
        $validated = $request->validate([
            'template' => ['sometimes', Rule::in(RegimeTemplate::keys())],
            'replace' => ['sometimes', 'boolean'],
            'revision' => ['nullable', 'integer', 'min:1'],
        ]);

        $saveRegime->applyTemplate(
            $class,
            RegimeTemplate::attributes($validated['template'] ?? RegimeTemplate::TWO_EXAMS),
            (bool) ($validated['replace'] ?? false),
            $validated['revision'] ?? null,
        );

        return back();
    }

    public function storeStudent(StoreStudentRequest $request, SchoolClass $class, StudentEnrollmentService $service, StudentListNormalizer $normalizer, StudentListImport $import): RedirectResponse
    {
        $this->authorizeHigherClass($class, 'manageAssessmentMoments');
        // A mesma normalização da importação por lista (espaços, NBSP e BOM nas pontas; sem distinguir maiúsculas).
        $number = $normalizer->trim((string) $request->validated('number'));
        $numberKey = $normalizer->numberKey($number);

        // A verificação e a inscrição correm sob o mesmo bloqueio da UC que a importação por lista usa (regime e
        // depois turma, pela mesma ordem): duas inscrições simultâneas, ou uma durante um lote, nunca duplicam o número.
        DB::transaction(function () use ($class, $service, $normalizer, $number, $numberKey, $request, $import): void {
            HigherEducationRegime::lockForClassIfPresent($class);
            SchoolClass::query()->whereKey($class->getKey())->lockForUpdate()->first();

            // O mesmo número já inscrito nesta UC é o mesmo estudante ou um conflito: nunca uma ficha nova.
            if ($number !== '') {
                $taken = $class->enrollments()->notAnnulled()->with('student.identity')->get()
                    ->contains(fn ($enrollment): bool => $normalizer->numberKey($enrollment->student?->identity?->school_number) === $numberKey);
                if ($taken) {
                    throw ValidationException::withMessages(['number' => __('Já está inscrito nesta unidade um estudante com o número :number. Para corrigir os dados, use «Corrigir» na linha desse estudante.', ['number' => $number])]);
                }
            }

            $name = $normalizer->trim((string) $request->validated('name'));
            ['row' => $row, 'existing' => $existing] = $import->classifyOne($class, $request->user(), $name, $number === '' ? null : $number, $request->validated('resolution'));

            if ($row->action === EnrollmentAction::CreateStudent) {
                $service->enrollNew($class, ['name' => $name, 'school_number' => $number === '' ? null : $number]);
                $this->flashEnrolled($row, __('Estudante inscrito.'));

                return;
            }
            if ($existing !== null) {
                $service->enrollExisting($class, $existing);
                $this->flashEnrolled($row, __('Inscrito com a ficha que já existia.'), 'success');

                return;
            }
            if ($row->annulledEnrollment !== null && $row->action === EnrollmentAction::None) {
                throw ValidationException::withMessages([
                    'duplicate' => $row->reason,
                    'duplicate_options' => 'restore,other',
                    'duplicate_enrollment' => $row->annulledEnrollment,
                ]);
            }
            throw $this->duplicateStudent($row);
        });

        return back();
    }

    public function annulEnrollment(Request $request, SchoolClass $class, string $enrollment, AnnulHigherEducationEnrollment $annul): RedirectResponse
    {
        $this->authorizeHigherClass($class, 'manageAssessmentMoments');
        $target = null;
        $targetUlid = $request->validate(['target' => ['nullable', 'string', 'max:26']])['target'] ?? null;
        if ($targetUlid !== null) {
            $target = SchoolClass::query()->where('ulid', $targetUlid)->whereKeyNot($class->getKey())->firstOrFail();
            $this->authorizeHigherClass($target, 'manageAssessmentMoments');
        }
        $annul->annul($class, $class->enrollments()->where('ulid', $enrollment)->firstOrFail(), $request->user(), $target);
        Inertia::flash('toast', ['type' => 'success', 'message' => $target === null
            ? __('Inscrição anulada. Pode repô-la em «Inscrições anuladas».')
            : __('Inscrição anulada nesta unidade e feita na unidade escolhida.')]);

        return back();
    }

    public function restoreEnrollment(Request $request, SchoolClass $class, string $enrollment, AnnulHigherEducationEnrollment $annul): RedirectResponse
    {
        $this->authorizeHigherClass($class, 'manageAssessmentMoments');
        $annul->restore($class, $class->enrollments()->where('ulid', $enrollment)->firstOrFail(), $request->user());
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Inscrição reposta.')]);

        return back();
    }

    /** O mesmo aviso da lista colada: o número é o de uma inscrição anulada. Sem ele, só `$quiet` avisa. */
    private function flashEnrolled(ClassifiedRow $row, string $message, ?string $quiet = null): void
    {
        if ($row->annulledEnrollment !== null && $row->warnings !== []) {
            Inertia::flash('toast', ['type' => 'warning', 'message' => $message.' '.implode(' ', $row->warnings)]);
        } elseif ($quiet !== null) {
            Inertia::flash('toast', ['type' => $quiet, 'message' => $message]);
        }
    }

    /**
     * Já há quem pareça ser este estudante: diz-se quem, e que escolhas há. Nada é criado. As escolhas
     * são as da lista colada: a mesma pessoa (quando há ficha que se pode usar) ou outra pessoa.
     */
    private function duplicateStudent(ClassifiedRow $row): ValidationException
    {
        $isRecord = $row->match?->isRecord() === true;
        $options = match (true) {
            $row->category === RowCategory::AssociationPending => ['same'],
            $row->category === RowCategory::PossibleDuplicate && $isRecord => ['same', 'other'],
            $row->category === RowCategory::PossibleDuplicate, $row->requiresNewRecordChoice => ['other'],
            default => [],
        };
        if ($options === []) {
            return ValidationException::withMessages(['number' => $row->reason]);
        }
        $message = match (true) {
            $row->match === null => $row->reason,
            $isRecord => __('Já existe a ficha «:name» (:number).', ['name' => $row->match->name, 'number' => $row->match->number ?? __('sem número')]),
            default => __('Já está inscrito nesta unidade «:name» (:number).', ['name' => $row->match->name, 'number' => $row->match->number ?? __('sem número')]),
        };

        return ValidationException::withMessages(['duplicate' => $message, 'duplicate_options' => implode(',', $options)]);
    }

    public function updateStudent(StoreStudentRequest $request, SchoolClass $class, string $enrollment, CorrectHigherEducationStudent $correct): RedirectResponse
    {
        $this->authorizeHigherClass($class, 'manageAssessmentMoments');
        // Pela relação da unidade: a inscrição de outra unidade (ou de outra conta) responde 404.
        $target = $class->enrollments()->where('ulid', $enrollment)->firstOrFail();
        $seen = $request->validate(['seen_name' => ['required', 'string'], 'seen_number' => ['nullable', 'string']]);
        $correct->execute($class, $target, (string) $request->validated('name'), $request->validated('number'), [
            'name' => $seen['seen_name'], 'number' => $seen['seen_number'] ?? null,
        ], $request->user());
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Dados do estudante corrigidos.')]);

        return back();
    }

    public function saveClassifications(SaveClassificationsRequest $request, SchoolClass $class, SaveHigherEducationClassifications $saveClassifications): RedirectResponse
    {
        $this->authorizeHigherClass($class, 'manageAssessmentMoments');
        $saveClassifications->execute(
            $class,
            $request->validated('scores', []),
            $request->validated('improvements', []),
            $request->user(),
            $request->validated('operation'),
        );

        return back();
    }

    public function storeExam(SaveExamRequest $request, SchoolClass $class, SaveHigherEducationExamAttempt $saveExamAttempt): RedirectResponse
    {
        $this->authorizeHigherClass($class, 'manageAssessmentMoments');
        $enrollment = $class->enrollments()->notAnnulled()->where('ulid', $request->validated('enrollment'))->firstOrFail();
        $saveExamAttempt->create($class, $enrollment, $request->safe()->except('enrollment'), $request->user());

        return back();
    }

    public function updateExam(SaveExamRequest $request, HigherEducationExamAttempt $attempt, SaveHigherEducationExamAttempt $saveExamAttempt): RedirectResponse
    {
        $class = $this->examClass($attempt);
        $saveExamAttempt->update($class, $attempt, $request->safe()->except('enrollment'), $request->user());

        return back();
    }

    public function considerExamAttempt(Request $request, SchoolClass $class, RecordConsideredExamAttempt $record): RedirectResponse
    {
        $this->authorizeHigherClass($class, 'manageAssessmentMoments');
        $validated = $request->validate([
            'enrollment' => ['required', 'string'],
            'attempt' => ['required', 'string'],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
            'revision' => ['nullable', 'integer', 'min:1'],
        ]);
        $enrollment = $class->enrollments()->notAnnulled()->where('ulid', $validated['enrollment'])->firstOrFail();
        $attempt = HigherEducationExamAttempt::query()->where('class_id', $class->id)->where('ulid', $validated['attempt'])->firstOrFail();

        $record->execute($class, $enrollment, $attempt, trim($validated['reason']), isset($validated['revision']) ? (int) $validated['revision'] : null, $request->user());
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Tentativa considerada registada.')]);

        return back();
    }

    public function concludeImprovements(Request $request, SchoolClass $class, ConcludeImprovementRecords $conclude): RedirectResponse
    {
        $this->authorizeHigherClass($class, 'manageAssessmentMoments');
        $validated = $request->validate([
            'operation' => ['required', 'ulid'],
            'pending' => ['present', 'array', 'max:2000'],
            'pending.*' => ['string'],
            'fingerprint' => ['required', 'string', 'size:64'],
        ]);

        $count = $conclude->execute($class, array_values($validated['pending']), $validated['fingerprint'], $validated['operation'], $request->user());
        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice('{0} Nenhuma decisão em falta.|{1} Registado «sem acréscimo» para 1 estudante.|[2,*] Registado «sem acréscimo» para :count estudantes.', $count, ['count' => $count])]);

        return back();
    }

    /**
     * A disciplina da unidade: a que já existe com esse código, ou uma nova
     * (que exige permissão para criar disciplinas).
     */
    private function findOrCreateSubject(StoreUnitRequest $request, SubjectCodeGenerator $codes): Subject
    {
        $code = $request->validated('code');
        $subject = filled($code) ? Subject::query()->where('code', $code)->first() : null;

        // Uma UC nunca reutiliza uma disciplina que a ESCOLA usa: renomear ou eliminar uma alteraria a outra.
        $usedBySchool = $subject !== null && SchoolClass::query()->inSchool()->where('subject_id', $subject->getKey())->exists();

        if ($subject !== null && ! $usedBySchool) {
            return $subject;
        }

        Gate::authorize('create', Subject::class);

        $assigned = (filled($code) && ! $usedBySchool) ? $code : $codes->for($request->validated('name'), null);

        if ($usedBySchool) {
            Inertia::flash('toast', ['type' => 'info', 'message' => __('O código :code já é usado por uma disciplina da escola; foi atribuído o código :assigned.', ['code' => $code, 'assigned' => $assigned])]);
        }

        return Subject::create([
            'name' => $request->validated('name'),
            'code' => $assigned,
        ]);
    }

    /**
     * A mesma UC, com a mesma edição, no mesmo ano: diz-se junto do campo, antes de criar seja o
     * que for. Com o mesmo código chegava à restrição da base de dados (erro 500); sem código,
     * criava em silêncio uma segunda disciplina e uma unidade igual. Códigos diferentes são
     * unidades diferentes. As consultas ficam na organização atual (âmbito global).
     */
    private function refuseRepeatedUnit(AcademicYear $year, StoreUnitRequest $request): void
    {
        $code = $request->validated('code');

        $repeated = SchoolClass::query()->where('academic_year_id', $year->id)->with('subject')->get()
            ->contains(fn (SchoolClass $unit): bool => UnitIdentity::repeats($unit, $code, (string) $request->validated('name'), (string) $request->validated('label')));

        if ($repeated) {
            throw ValidationException::withMessages(['label' => __('Já existe esta unidade curricular com essa edição / turma neste ano letivo. Indique outra edição / turma.')]);
        }
    }

    private function authorizeHigherClass(SchoolClass $class, string $ability): void
    {
        abort_unless($class->academicYear()->where('education_level', EducationLevel::Higher)->exists(), 404);
        Gate::authorize($ability, $class);
    }
}
