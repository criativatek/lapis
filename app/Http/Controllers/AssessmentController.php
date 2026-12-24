<?php

namespace App\Http\Controllers;

use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\Instrument;
use App\Models\InstrumentStatus;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Assessment\AssessmentSummaryQuery;
use App\Support\Retention\ResolveSelectedAcademicYear;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Avaliações (§X): a read-only view of the instruments a teacher already
 * created, framed as "what's happening" rather than "what I built". Creating
 * one hands off to instruments.create; correcting one hands off to
 * instruments.show/Grid.vue — nothing here writes an Instrument.
 */
class AssessmentController extends Controller
{
    public function __construct(protected AssessmentSummaryQuery $summary) {}

    public function index(Request $request, ResolveSelectedAcademicYear $resolveYear): Response
    {
        $status = $request->query('status');
        $purpose = $request->query('purpose');
        $academicPeriodId = $request->query('period') !== null ? (int) $request->query('period') : null;

        // O ano letivo escolhido no chip é o contexto da lista, como em «Turmas»: por omissão só
        // os elementos desse ano; `?ano=todos` mostra todos. Sem ano resolvido não há nada a filtrar.
        $selectedYear = $resolveYear->forRequest(AcademicYear::query()->forSchool()->get(), $request);
        $yearId = $selectedYear !== null && $request->query('ano') !== 'todos' ? (int) $selectedYear->getKey() : null;
        $showAllYears = $yearId === null;

        // Filtro de leitura por turma (`?turma=<ulid>`, o destino dos cartões do Painel): só vale para uma
        // turma que o professor leciona; qualquer outro valor é ignorado, sem revelar nada.
        $classFilter = null;
        $requestedClass = $request->query('turma');

        if (is_string($requestedClass) && preg_match('/^[0-9a-z]{26}$/i', $requestedClass) === 1) {
            $label = SchoolClass::query()->taughtBy($this->user())->inSchool()->where('ulid', $requestedClass)->value('label');
            $classFilter = $label === null ? null : ['ulid' => $requestedClass, 'label' => (string) $label];
        }

        $classOptions = $this->classOptionsFor($this->user(), $yearId);

        return Inertia::render('assessments/Index', [
            'assessments' => $this->summary->listFor($this->user(), $status, $purpose, $academicPeriodId, $yearId, $classFilter['ulid'] ?? null),
            'yearFilter' => [
                'label' => $selectedYear?->label,
                'showingAll' => $showAllYears,
                'otherYearsCount' => $yearId === null ? 0 : $this->summary->countOutsideYear($this->user(), $yearId),
            ],
            'filters' => ['status' => $status, 'purpose' => $purpose, 'period' => $academicPeriodId, 'class' => $classFilter],
            'statusOptions' => array_map(
                fn (InstrumentStatus $case) => ['value' => $case->value, 'label' => $case->label()],
                InstrumentStatus::cases(),
            ),
            'purposeOptions' => [
                ['value' => 'diagnostic', 'label' => AssessmentSummaryQuery::purposeLabel('diagnostic')],
                ['value' => 'formative', 'label' => AssessmentSummaryQuery::purposeLabel('formative')],
                ['value' => 'summative', 'label' => AssessmentSummaryQuery::purposeLabel('summative')],
                ['value' => 'other', 'label' => AssessmentSummaryQuery::purposeLabel('other')],
            ],
            'periodOptions' => $this->periodOptionsFor($this->user(), $yearId),
            'classOptions' => $classOptions,
            // Só para o vazio sem turmas dizer a causa certa: as turmas estão noutro ano, ou só se observam.
            'hasClassesInOtherYears' => $classOptions === [] && $yearId !== null && $this->hasWritableClassesOutsideYear($this->user(), $yearId),
            'hasOnlyObservedClasses' => $classOptions === [] && SchoolClass::query()
                ->taughtBy($this->user())->inSchool()->notArchived()
                ->when($yearId !== null, fn ($query) => $query->where('academic_year_id', $yearId))
                ->exists(),
        ]);
    }

    /**
     * Same authorization pattern as InstrumentController::show() — the acting
     * teacher must teach this instrument's class. There is no InstrumentPolicy;
     * SchoolClassPolicy is what every instrument action already gates on.
     */
    public function show(Instrument $instrument): Response|RedirectResponse
    {
        Gate::authorize('view', $instrument->schoolClass);

        if ($instrument->status === InstrumentStatus::Draft) {
            return to_route('instruments.edit', $instrument->ulid);
        }

        return Inertia::render('assessments/Show', $this->summary->summaryFor($instrument));
    }

    /**
     * Only the periods the teacher's own instruments actually use — not every
     * period of every academic year, most of which would never match a row —
     * and, with a year in view, only the periods of that year.
     *
     * @return array<int, array{id: int, label: string}>
     */
    protected function periodOptionsFor(User $teacher, ?int $academicYearId = null): array
    {
        $periodIds = Instrument::query()
            ->whereHas('schoolClass.teachers', fn ($query) => $query->whereKey($teacher->getKey()))
            ->when($academicYearId !== null, fn ($query) => $query->whereHas('schoolClass', fn ($class) => $class->where('academic_year_id', $academicYearId)))
            ->distinct()
            ->pluck('academic_period_id');

        return AcademicPeriod::whereIn('id', $periodIds)
            ->orderBy('sequence')
            ->get(['id', 'label'])
            ->map(fn (AcademicPeriod $period) => ['id' => $period->id, 'label' => $period->label])
            ->values()
            ->all();
    }

    /**
     * "Nova avaliação" needs a class before instruments.create's own route
     * even resolves (turma is a required URL segment, not a form field) —
     * this is the picker's source list, same teaches-the-class scoping as
     * everywhere else in this controller.
     *
     * @return array<int, array{ulid: string, label: string}>
     */
    protected function classOptionsFor(User $teacher, ?int $academicYearId = null): array
    {
        // Só as turmas onde se pode criar um elemento: não as que só se observa nem as arquivadas,
        // e, com um ano em vista, só as desse ano.
        return SchoolClass::query()
            ->writtenBy($teacher)->inSchool()
            ->notArchived()
            ->when($academicYearId !== null, fn ($query) => $query->where('academic_year_id', $academicYearId))
            ->orderBy('label')
            ->get(['ulid', 'label'])
            ->map(fn (SchoolClass $class) => ['ulid' => $class->ulid, 'label' => $class->label])
            ->values()
            ->all();
    }

    protected function hasWritableClassesOutsideYear(User $teacher, int $academicYearId): bool
    {
        return SchoolClass::query()
            ->writtenBy($teacher)->inSchool()
            ->notArchived()
            ->where('academic_year_id', '!=', $academicYearId)
            ->exists();
    }

    protected function user(): User
    {
        /** @var User $user */
        $user = request()->user();

        return $user;
    }
}
