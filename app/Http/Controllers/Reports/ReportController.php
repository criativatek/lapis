<?php

namespace App\Http\Controllers\Reports;

use App\Domain\Reporting\BehaviourRating;
use App\Domain\Reporting\ComplementaryIndicator;
use App\Domain\Reporting\IndicatorStanding;
use App\Domain\Reporting\LearningAttitude;
use App\Domain\Reporting\PlanningCompliance;
use App\Domain\Reporting\SectionCatalogue;
use App\Domain\Reporting\SectionKey;
use App\Http\Controllers\Controller;
use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentKind;
use App\Models\AssessmentMomentStatus;
use App\Models\Domain;
use App\Models\Enrollment;
use App\Models\EvidenceKind;
use App\Models\InterimAssessment;
use App\Models\Report;
use App\Models\ReportSection;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateKind;
use App\Models\ReportTone;
use App\Models\ReportType;
use App\Models\SchoolClass;
use App\Models\User;
use App\Rules\BelongsToCurrentOrganization;
use App\Rules\BelongsToCurrentOrganizationSchoolClass;
use App\Rules\BelongsToCurrentOrganizationSchoolEnrollment;
use App\Services\Audit\AuditLog;
use App\Services\Documents\DocumentIdentity;
use App\Services\Documents\SchoolLogoService;
use App\Services\Reporting\ComposeReport;
use App\Services\Reporting\CreateReport;
use App\Services\Reporting\DeriveReport;
use App\Services\Reporting\Export\ReportDocumentBuilder;
use App\Services\Reporting\FinalizeReport;
use App\Services\Reporting\MomentReportBasis;
use App\Services\Reporting\ReportCapabilities;
use App\Services\Reporting\ReportComparison;
use App\Services\Reporting\ReportLibraryProvider;
use App\Services\Reporting\ReportListing;
use App\Services\Reporting\ReportNotices;
use App\Services\Reporting\Sections\Handover\HandoverNoteComposer;
use App\Services\Reporting\Sections\StudentAttendanceAbsences;
use App\Services\Reporting\Templates\TemplateResolver;
use App\Services\Reporting\UpdateReportMoment;
use App\Services\Reporting\Writing\ReportWritingAssistant;
use App\Services\Reporting\Writing\WritingMode;
use App\Support\Entitlements\Entitlements;
use App\Support\Reporting\ReportMomentException;
use App\Support\Tenancy\CurrentOrganization;
use App\Support\Usage\UsageEventType;
use App\Support\Usage\UsageRecorder;
use App\Support\Usage\UsageSnapshots;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Relatórios — the module's own home (§53, §54, §60).
 *
 * A report here is an object with a life: created, edited, finalized, exported,
 * reused. The pauta — the sheet of decided grades — is a different artifact
 * altogether: a table of classifications, not a document with sections and an
 * author. It used to sit inside this module as `pautas.*`; it now lives in
 * Avaliação as the Pauta de Avaliação (`evaluation-sheets.*`), which says the
 * same thing and more. Nothing here reads it, and nothing here writes it.
 *
 * THE FLOW IS ONE PAGE WITH STEPS, NOT A WIZARD (§60). Choosing a type, a
 * context and the sections happens on a single screen; everything after that is
 * editing what came out. A teacher writing their fourth report of the term
 * should not be walked through eight screens to say «7.º A, 2.º Semestre».
 */
class ReportController extends Controller
{
    /** O tamanho máximo da nota de quem passa a turma (E15-6). */
    public const HANDOVER_NOTE_MAX = 5000;

    public function __construct(
        protected ReportListing $listing,
        protected ReportCapabilities $capabilities,
        protected CreateReport $creator,
        protected ComposeReport $composer,
        protected DocumentIdentity $identity,
        protected ReportDocumentBuilder $documents,
        protected ReportLibraryProvider $library,
        protected TemplateResolver $templates,
        protected ReportWritingAssistant $assistant,
        protected AuditLog $audit,
    ) {}

    public function index(Request $request, Entitlements $entitlements): Response
    {
        Gate::authorize('viewAny', Report::class);

        $filters = [
            'type' => $request->query('type'),
            'status' => $request->query('status'),
            'class_id' => $request->query('class_id') !== null ? (int) $request->query('class_id') : null,
        ];

        $listing = $this->listing->for($this->user(), $filters);

        return Inertia::render('reports/Index', [
            'reports' => $listing['rows'],
            'total' => $listing['total'],
            'filters' => $filters,
            // Which kinds this school's plan allows, so the "Novo relatório"
            // menu offers exactly what will actually be accepted (§4).
            'availableTypes' => array_map(
                fn (ReportType $type) => ['value' => $type->value, 'label' => $type->label()],
                $this->capabilities->availableTypes(),
            ),
            'statuses' => ReportListing::statusOptions(),
            'classes' => $this->teachingClasses(),
            // The «Documentos da turma» card. The map reads Estratégias e
            // Medidas, so it is offered only where that module is.
            'canOpenMeasuresMap' => $entitlements->allows('interventions'),
        ]);
    }

    /**
     * The creation screen: type, context, sections — in that order, on one page.
     */
    public function create(Request $request): Response
    {
        Gate::authorize('create', Report::class);

        $types = $this->capabilities->availableTypes();
        $requested = ReportType::tryFrom((string) $request->query('type'));
        $type = $requested !== null && in_array($requested, $types, strict: true)
            ? $requested
            : ($types[0] ?? ReportType::SchoolClass);

        return Inertia::render('reports/Create', [
            'type' => $type->value,
            'availableTypes' => array_map(
                fn (ReportType $available) => ['value' => $available->value, 'label' => $available->label()],
                $types,
            ),
            'classes' => $this->teachingClasses(),
            // The whole catalogue, including what this plan cannot produce, so
            // the checklist explains the boundary instead of hiding it (§4).
            'catalogue' => $this->capabilities->catalogueFor($type),
            'tones' => array_map(
                fn (ReportTone $tone) => [
                    'value' => $tone->value,
                    'label' => $tone->label(),
                    'description' => $tone->description(),
                ],
                $this->capabilities->availableTones(),
            ),
            // A school-wide report has no class to take its year from, so the
            // year is chosen directly (§24).
            'academicYears' => array_values(AcademicYear::query()
                ->forSchool()
                ->orderByDesc('starts_on')
                ->get()
                ->map(fn (AcademicYear $year) => ['id' => $year->id, 'label' => $year->label])
                ->all()),
            // §21: the filters a Registos report is built with. Sent for every
            // type — the form only shows them for the one that uses them.
            'recordKinds' => array_map(
                fn (EvidenceKind $kind) => [
                    'value' => $kind->value,
                    'label' => $kind->label(),
                    'group' => $kind->group()->label(),
                ],
                // Passo A (Fase 1 desligada): os três tipos novos não entram nos filtros.
                EvidenceKind::offeredCases(),
            ),
            // §16, §17: which arrangements this teacher may start from, and
            // which one is pre-selected so a common case needs no choice.
            'templates' => $this->templates->optionsFor($this->user(), $type),
            'preferredTemplate' => $this->templates->preferredFor($this->user(), $type)?->ulid,
            // Richer prefill hints — the same mechanism `type` already is,
            // taught to carry more. Arriving from Acompanhamento do Aluno's
            // «Gerar relatório», this is how the teacher's turma/aluno/período
            // reach the form without being re-picked by hand.
            'preselected' => $this->preselectedFrom($request),
            // §50: the logo question is only worth asking of a school that has
            // one. Its absence is not an empty checkbox — it is no checkbox.
            'hasSchoolLogo' => $this->identity->forCurrentOrganization()['has_logo'] === true,
            // A passagem de testemunho (E15-6) termina, no máximo, hoje — o dia da
            // organização, que o formulário usa como limite da data final.
            'today' => $this->organizationToday()->toDateString(),
        ]);
    }

    /**
     * Turma, aluno and período from a query string, resolved and checked
     * against each other — never trusted as-is.
     *
     * A QUERY PARAMETER IS A SUGGESTION FROM A LINK, NOT AN INSTRUCTION. A
     * ulid or id that does not resolve, that does not belong to this
     * teacher, or that does not belong to the class it arrived with, is
     * silently dropped — the screen still opens, with less prefilled, rather
     * than refusing to load or trusting an id the teacher does not actually
     * have (the same principle InterventionController::prefillFrom already
     * applies to `aluno`).
     *
     * @return array<string, mixed>|null
     */
    protected function preselectedFrom(Request $request): ?array
    {
        $classUlid = $request->query('class');
        $class = is_string($classUlid) && $classUlid !== ''
            ? SchoolClass::query()->inSchool()->where('ulid', $classUlid)->first()
            : null;

        if ($class === null || ! Gate::allows('view', $class)) {
            return null;
        }

        $enrollmentUlid = $request->query('enrollment');
        $enrollment = is_string($enrollmentUlid) && $enrollmentUlid !== ''
            ? Enrollment::where('ulid', $enrollmentUlid)->where('class_id', $class->id)->first()
            : null;

        $periodId = $request->query('period');
        $period = is_numeric($periodId)
            ? AcademicPeriod::where('academic_year_id', $class->academic_year_id)->find((int) $periodId)
            : null;

        return [
            'class_id' => $class->id,
            'enrollment_id' => $enrollment?->id,
            'academic_period_id' => $period?->id,
        ];
    }

    /**
     * Periods, enrolments and kept photographs for one class — fetched when the
     * teacher picks a class, so the creation screen does not ship every class's
     * context up front.
     */
    public function context(SchoolClass $class): JsonResponse
    {
        Gate::authorize('view', $class);

        // O final consolidado EM VIGOR de cada período (nunca um substituído nem anulado): um
        // relatório lê a situação atual e pode dizer números diferentes. Só informa.
        $consolidated = AssessmentMoment::query()
            ->where('class_id', $class->id)
            ->whereNotNull('academic_period_id')
            ->where('status', AssessmentMomentStatus::Valid->value)
            ->whereIn('kind', [AssessmentMomentKind::PeriodFinal->value, AssessmentMomentKind::YearFinal->value])
            // Na última unidade, o final dela ganha ao do ano: fica o último lido.
            ->orderByDesc('kind')
            ->orderBy('confirmed_at')
            ->get(['id', 'ulid', 'academic_period_id', 'reference_date', 'statistics_hash', 'version'])
            ->mapWithKeys(fn (AssessmentMoment $moment): array => [(int) $moment->academic_period_id => [
                'reference_date' => $moment->reference_date->toDateString(),
                'href' => route('evaluation-sheets.history', $class->ulid).'#momento-'.$moment->ulid,
                // M5: o momento pode servir de base ao relatório, se guardou a leitura estatística.
                'moment' => $moment->statistics_hash === null ? null : $moment->ulid,
            ]]);

        return response()->json([
            'periods' => AcademicPeriod::query()
                ->where('academic_year_id', $class->academic_year_id)
                ->orderBy('sequence')
                ->get()
                ->map(fn (AcademicPeriod $period) => ['id' => $period->id, 'label' => $period->label, 'consolidated' => $consolidated[$period->id] ?? null])
                ->all(),
            'enrollments' => $class->activeEnrollments()
                ->with('student.identity')
                ->inClassOrder()
                ->get()
                ->map(fn ($enrollment) => [
                    'id' => $enrollment->id,
                    'class_number' => $enrollment->class_number,
                    'name' => optional($enrollment->student->identity)->display_name ?? '(sem identidade)',
                ])
                ->all(),
            // §30: a report may be built ON a photograph rather than on live
            // data, and then it never reconstructs it.
            // Só as que estão em vigor: as substituídas por retificação não se
            // oferecem para um relatório novo (E08). Os relatórios já feitos
            // sobre elas guardam a sua própria cópia e abrem como estavam.
            // M5: os momentos em vigor, pela ordem do histórico. Um sem leitura estatística
            // guardada aparece desativado, com o motivo.
            'moments' => app(MomentReportBasis::class)->optionsFor($class),
            'interimAssessments' => InterimAssessment::query()
                ->inForce()
                ->where('class_id', $class->id)
                ->orderByDesc('reference_date')
                ->get()
                ->map(fn (InterimAssessment $interim) => [
                    'id' => $interim->id,
                    'name' => $interim->name,
                    'reference_date' => $interim->reference_date->toDateString(),
                ])
                ->all(),
        ]);
    }

    public function store(Request $request, UsageRecorder $usage): RedirectResponse
    {
        Gate::authorize('create', Report::class);

        $data = $request->validate([
            // A síntese de avaliação (E13) cria-se só na área do acompanhamento.
            'type' => ['required', Rule::enum(ReportType::class)->except([ReportType::AccompanimentSynthesis])],
            // BelongsToCurrentOrganization, never a bare `exists:` — that rule
            // runs on the query builder and never sees the tenant scope.
            // A Registos report may span every class this teacher has, and a
            // school-wide one has no class at all. Every other type needs one.
            'class_id' => [
                Rule::requiredIf(fn () => ! in_array(
                    $request->input('type'),
                    [ReportType::Records->value, ReportType::School->value],
                    strict: true,
                )),
                'nullable',
                new BelongsToCurrentOrganizationSchoolClass,
            ],
            'academic_year_id' => ['nullable', new BelongsToCurrentOrganization(AcademicYear::class, 'id', fn ($query) => $query->forSchool())],
            // §21: the filters a Registos report is built with.
            'kinds' => ['nullable', 'array'],
            'kinds.*' => [Rule::enum(EvidenceKind::class)],
            'starts_on' => ['nullable', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'detailed' => ['nullable', 'boolean'],
            // §16: a template is a starting point. Resolved against what this
            // teacher may actually use, so a ulid from elsewhere is ignored
            // rather than trusted.
            'template' => ['nullable', 'string', 'max:40'],
            'academic_period_id' => ['nullable', new BelongsToCurrentOrganization(AcademicPeriod::class, 'id', fn ($query) => $query->whereIn('academic_year_id', AcademicYear::query()->forSchool()->select('academic_years.id')))],
            'enrollment_id' => ['nullable', new BelongsToCurrentOrganizationSchoolEnrollment],
            'interim_assessment_id' => ['nullable', new BelongsToCurrentOrganization(InterimAssessment::class, 'id', fn ($query) => $query->whereIn('class_id', SchoolClass::query()->inSchool()->select('classes.id')))],
            // M5: a versão de um momento consolidado em que o relatório se apoia (o `ulid`).
            'moment' => ['nullable', 'string', 'max:40'],
            'tone' => ['nullable', Rule::enum(ReportTone::class)],
            'title' => ['nullable', 'string', 'max:200'],
            'sections' => ['nullable', 'array'],
            'sections.*' => ['string', 'max:64'],
            // A nota de quem passa a turma (E15-6), já na criação. Só a passagem de
            // testemunho a lê; cifrada em repouso com os outros contributos do professor.
            'handover_note' => ['nullable', 'string', 'max:'.self::HANDOVER_NOTE_MAX],
            // §28, §57: naming students on a class-wide document is an explicit
            // decision, never a default.
            'name_students' => ['nullable', 'boolean'],
            // §50: so is putting the school's logo on it. Having uploaded one
            // for the school's own screens is not a decision about what every
            // document leaving the building looks like.
            'show_logo' => ['nullable', 'boolean'],
            // EE21: as notas das exceções à aplicação só entram por escolha expressa.
            'exception_notes' => ['nullable', 'boolean'],
        ]);

        $type = ReportType::from($data['type']);

        // Cast to int before finding: an array id would resolve a collection,
        // which is a different (and unauthorised) thing to hand a policy.
        $class = ($data['class_id'] ?? null) === null
            ? null
            : SchoolClass::query()->inSchool()->findOrFail((int) $data['class_id']);

        if ($class !== null) {
            Gate::authorize('view', $class);
        }

        $period = ($data['academic_period_id'] ?? null) === null
            ? null
            : AcademicPeriod::findOrFail((int) $data['academic_period_id']);

        $interim = ($data['interim_assessment_id'] ?? null) === null
            ? null
            : InterimAssessment::findOrFail((int) $data['interim_assessment_id']);

        $moment = $this->momentFrom($data['moment'] ?? null);

        // Um momento intercalar abre o relatório intercalar que já existe, como hoje.
        if ($moment !== null && $moment->isInterim()) {
            $interim = $moment->interimAssessment;
            $moment = null;
        }

        if ($class !== null) {
            $this->guardBelongsToClass($class, $period, $interim);
        }

        $tone = ReportTone::tryFrom((string) ($data['tone'] ?? '')) ?? ReportTone::Objective;
        $options = [
            'name_students' => (bool) ($data['name_students'] ?? false),
            'show_logo' => (bool) ($data['show_logo'] ?? false),
        ];
        $template = $this->templates->resolve($this->user(), $type, $data['template'] ?? null);

        if ($type === ReportType::ClassHandover) {
            return $this->storeClassHandover($this->requireClass($class), $period, $data, $options, $usage);
        }

        try {
            $report = $this->createReport($type, $class, $period, $interim, $moment, $data, $options, $tone, $template);
        } catch (ReportMomentException $exception) {
            throw ValidationException::withMessages(['moment' => $exception->getMessage()]);
        }

        $usage->action(UsageEventType::ReportCreated, $report);

        return redirect()->route('reports.show', $report);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $options
     */
    protected function createReport(
        ReportType $type,
        ?SchoolClass $class,
        ?AcademicPeriod $period,
        ?InterimAssessment $interim,
        ?AssessmentMoment $moment,
        array $data,
        array $options,
        ReportTone $tone,
        ?ReportTemplate $template,
    ): Report {
        return match ($type) {
            ReportType::Student => $this->creator->forStudent(
                enrollment: $this->enrollmentIn($this->requireClass($class), $data['enrollment_id'] ?? null),
                author: $this->user(),
                period: $period,
                sectionKeys: $data['sections'] ?? null,
                tone: $tone,
                options: [...$options, 'exception_notes' => (bool) ($data['exception_notes'] ?? false)],
                title: $data['title'] ?? null,
                template: $template,
                moment: $moment,
            ),
            ReportType::School => $this->creator->forSchool(
                year: $this->yearFor($class, $data['academic_year_id'] ?? null),
                author: $this->user(),
                period: $period,
                sectionKeys: $data['sections'] ?? null,
                tone: $tone,
                title: $data['title'] ?? null,
                template: $template,
            ),
            ReportType::Records => $this->creator->forRecords(
                year: $this->yearFor($class, $data['academic_year_id'] ?? null),
                author: $this->user(),
                class: $class,
                enrollment: ($data['enrollment_id'] ?? null) === null || $class === null
                    ? null
                    : $this->enrollmentIn($class, $data['enrollment_id']),
                period: $period,
                startsOn: ($data['starts_on'] ?? null) === null ? null : Carbon::parse($data['starts_on']),
                endsOn: ($data['ends_on'] ?? null) === null ? null : Carbon::parse($data['ends_on']),
                sectionKeys: $data['sections'] ?? null,
                tone: $tone,
                options: [
                    ...$options,
                    'kinds' => array_values($data['kinds'] ?? []),
                    'detailed' => (bool) ($data['detailed'] ?? false),
                ],
                title: $data['title'] ?? null,
                template: $template,
            ),
            default => $this->creator->forClass(
                class: $this->requireClass($class),
                author: $this->user(),
                period: $period,
                interim: $interim,
                sectionKeys: $data['sections'] ?? null,
                tone: $tone,
                options: $options,
                title: $data['title'] ?? null,
                template: $template,
                moment: $moment,
            ),
        };
    }

    /**
     * O momento consolidado escolhido, pelo `ulid`, dentro da organização (o escopo de
     * organização do modelo faz de um `ulid` alheio um 404, nunca um dado de outro).
     */
    protected function momentFrom(mixed $ulid): ?AssessmentMoment
    {
        if (! is_string($ulid) || $ulid === '') {
            return null;
        }

        $moment = AssessmentMoment::query()->where('ulid', $ulid)->first();

        if ($moment === null) {
            throw ValidationException::withMessages(['moment' => 'Este momento já não existe.']);
        }

        Gate::authorize('view', $moment->schoolClass);

        return $moment;
    }

    /**
     * A SÍNTESE DE PASSAGEM DE TESTEMUNHO (E15-6).
     *
     * QUEM A PREPARA: quem leciona a turma sem ser observador
     * (`SchoolClassPolicy::prepareHandover`). Ler é de quem leciona a turma, como
     * qualquer relatório dela — o observador consulta, não prepara.
     *
     * O INTERVALO: as duas datas, se vierem; senão o período escolhido; senão do início
     * do ano letivo até hoje. «Hoje» é o dia da organização, e o intervalo nunca termina
     * depois dele: um período que ainda decorre lê-se até hoje.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $options
     */
    protected function storeClassHandover(
        SchoolClass $class,
        ?AcademicPeriod $period,
        array $data,
        array $options,
        UsageRecorder $usage,
    ): RedirectResponse {
        Gate::authorize('prepareHandover', $class);

        $today = $this->organizationToday();
        $yearStart = CarbonImmutable::parse($class->academicYear->starts_on->toDateString(), $today->getTimezone());

        $startsOn = match (true) {
            ($data['starts_on'] ?? null) !== null => CarbonImmutable::parse((string) $data['starts_on'], $today->getTimezone())->startOfDay(),
            $period !== null => CarbonImmutable::parse($period->starts_on->toDateString(), $today->getTimezone()),
            default => $yearStart,
        };

        $endsOn = match (true) {
            ($data['ends_on'] ?? null) !== null => CarbonImmutable::parse((string) $data['ends_on'], $today->getTimezone())->startOfDay(),
            $period !== null => CarbonImmutable::parse($period->ends_on->toDateString(), $today->getTimezone()),
            default => $today,
        };

        // Um período que ainda decorre lê-se até hoje; uma data final escolhida à mão
        // para lá de hoje recusa-se, com a razão.
        if (($data['ends_on'] ?? null) === null && $endsOn->greaterThan($today)) {
            $endsOn = $today;
        }

        if ($endsOn->greaterThan($today)) {
            return back()->withErrors(['ends_on' => 'O período de referência termina, no máximo, hoje.'])->withInput();
        }

        if ($startsOn->greaterThan($endsOn)) {
            return back()->withErrors(['starts_on' => 'O período de referência começa antes de terminar: a data inicial não pode ser posterior à final.'])->withInput();
        }

        $report = $this->creator->forClassHandover(
            class: $class,
            author: $this->user(),
            startsOn: $startsOn,
            endsOn: $endsOn,
            sectionKeys: $data['sections'] ?? null,
            options: $options,
            title: $data['title'] ?? null,
        );

        $note = trim((string) ($data['handover_note'] ?? ''));

        if ($note !== '') {
            $report->update([
                'teacher_input' => [HandoverNoteComposer::INPUT_KEY => $note],
                'teacher_input_version' => Report::CURRENT_TEACHER_INPUT_VERSION,
            ]);

            $this->composer->generate($report->fresh() ?? $report);
        }

        $usage->action(UsageEventType::ReportCreated, $report);

        return redirect()->route('reports.show', $report);
    }

    /** «Hoje» na organização em que se trabalha (o seu fuso), à meia-noite local. */
    protected function organizationToday(): CarbonImmutable
    {
        return app(CurrentOrganization::class)->get()->today();
    }

    /**
     * The report itself: the editor for a draft, the frozen document for a
     * finalized one.
     */
    public function show(Request $request, Report $report, ReportComparison $comparison): Response
    {
        Gate::authorize('view', $report);

        $report->load(['sections', 'author', 'finalizer', 'basedOn', 'schoolClass.subject', 'enrollment.student.identity']);

        return Inertia::render('reports/Show', [
            'report' => $this->payload($report),
            'sections' => $this->sectionsPayload($report),
            // A FINALIZED REPORT SHOWS ITS OWN LETTERHEAD, not the school's
            // current one. That is the whole point of freezing it (§39).
            'identity' => $this->letterhead($report),
            // What the document is called, composed once for all three
            // renderings so the screen cannot disagree with the PDF (§47).
            'heading' => $this->documents->heading($report),
            // De que dia são os dados (ReportNotices), como no PDF e no Word.
            'notices' => app(ReportNotices::class)->forScreen($report),
            // M5: o que mudou no momento em que o relatório se apoia (só no ecrã, nunca no documento).
            'momentState' => app(MomentReportBasis::class)->stateFor($report),
            // §14: the caption under the signature rule, read from the same
            // constant the three renderings read. Copy duplicated on the
            // screen is copy that drifts from the file — which is exactly how
            // «O(A) professor(a)» outlived its removal from the document.
            'signatureCaption' => ReportDocumentBuilder::SIGNATURE_CAPTION,
            // §50: the logo is a decision, and the screen has to be able to
            // state it, revise it while the report is a draft, and explain the
            // case where there is nothing to decide about.
            'logo' => [
                'shown' => $report->showsLogo(),
                // The school's own file, not this report's frozen copy: what
                // this answers is «is there a logo available to turn on».
                'available' => $this->identity->forCurrentOrganization()['has_logo'] === true,
            ],
            // §35: what moved since the report this one started from. Facts, and
            // no causation.
            //
            // PRO AND INSTITUCIONAL. «Comparação entre períodos» is one of the
            // rows Matriz Mestre §6 reserves for them, and «Desde o relatório
            // anterior» is exactly that reading: two documents, two moments,
            // and the movement between them. Computed only when the plan
            // includes it, so a Base report's props carry no comparison at all
            // rather than one the page would have to hide.
            // A passagem de testemunho não compara resultados: não os tem.
            // E só com um relatório de origem que quem lê possa abrir: o rascunho de outro
            // autor é privado, e compará-lo seria lê-lo.
            'comparison' => $this->capabilities->allowsAnalytics() && ! $report->isClassHandover()
                && ($report->basedOn === null || Gate::allows('view', $report->basedOn))
                ? $comparison->for($report)
                : null,
            'characterisation' => $this->characterisationOptions($report),
            // §14: what a difficulty can be, and which strategies answer each
            // one. Only sent when the plan includes the sections that use it.
            // Nem a biblioteca nem a lista de alunos vão para o ecrã de uma passagem de
            // testemunho: não tem as secções que as usam.
            'library' => $this->capabilities->allowsPedagogicalAnalysis() && ! $report->isClassHandover() ? [
                'difficulties' => $this->library->difficulties($report->schoolClass?->subject_id),
                'strategies' => $this->library->strategiesByDifficulty(),
                // The domains a difficulty may be associated with are this
                // subject's own, not a free-text field: the association is what
                // lets the report quote a figure beside it.
                'domains' => $this->domainsOf($report),
            ] : null,
            // The roster, for the section that may name students — and only for
            // that. Nothing else on this page needs it.
            'enrollments' => $this->capabilities->allowsPedagogicalAnalysis() && ! $report->isClassHandover()
                ? $this->rosterOf($report)
                : [],
            'can' => [
                'update' => Gate::allows('update', $report),
                'finalize' => Gate::allows('finalize', $report),
                'delete' => Gate::allows('delete', $report),
                'export' => Gate::allows('export', $report),
                'derive' => Gate::allows('derive', $report),
            ],
            // §18: which kinds of template this teacher may save the draft's
            // arrangement into. Both false on Base, where the panel is hidden.
            // A passagem de testemunho tem estrutura fixa: não se guarda como modelo.
            'canSaveTemplate' => [
                'personal' => $report->type->hasTemplates() && Gate::allows('createKind', [ReportTemplate::class, ReportTemplateKind::Personal]),
                'institutional' => $report->type->hasTemplates() && Gate::allows('createKind', [ReportTemplate::class, ReportTemplateKind::Institutional]),
            ],
            // The writing assistant, and why it is off when it is off. A button
            // that can only fail is never shown (§41 of the IA brief).
            'ai' => [
                // Nunca numa passagem de testemunho (E15-6): nenhuma secção dela chega a
                // um motor de IA, e o ecrã nem oferece o assistente.
                'available' => ! $report->isClassHandover() && $this->assistant->isAvailable($report->schoolClass),
                'reason' => $this->assistant->unavailableReason($report->schoolClass),
                'modes' => WritingMode::options(),
            ],
            // A suggestion is a transient answer to one click, so it travels in
            // the session and is gone on the next visit. It is never stored on
            // the report: nothing is written until the teacher accepts (§19).
            'rewrite' => $request->session()->get('rewrite'),
            'rewriteError' => $request->session()->get('rewriteError'),
        ]);
    }

    /**
     * The sections a screen should show.
     *
     * A DRAFT SHOWS ITS ROWS; A FINALIZED REPORT SHOWS ITS DOCUMENT. Reading
     * the rows of a finished report would put today's regenerated text on a
     * page that was signed months ago — the rows are how it was assembled, the
     * document is what it says (§37).
     *
     * @return list<array<string, mixed>>
     */
    protected function sectionsPayload(Report $report): array
    {
        if ($report->isFinalized()) {
            return array_values(array_map(fn ($section): array => [
                'ulid' => null,
                'key' => (string) ($section['key'] ?? ''),
                'heading' => (string) ($section['heading'] ?? ''),
                'position' => (int) ($section['position'] ?? 0),
                'included' => true,
                'body' => $section['body'] ?? null,
                // The same structure the .docx and the PDF are built from, so
                // the screen renders a list as a list instead of printing the
                // marker a composer wrote (§10, §37).
                'blocks' => $this->documents->blocks($section['body'] ?? null),
                'edited' => (bool) ($section['edited'] ?? false),
                'can_restore' => false,
                'has_content' => true,
                'sources' => $section['sources'] ?? [],
                // Finalizado: o gravado tal como está; só sem `data.tables` (até à 0.322.0) se deriva a tabela antiga.
                'data' => StudentAttendanceAbsences::storedTables((string) ($section['key'] ?? ''), $section['data'] ?? null),
            ], (array) data_get($report->document, 'sections', [])));
        }

        return array_values($report->sections->map(fn (ReportSection $section) => [
            'ulid' => $section->ulid,
            'key' => $section->key,
            'heading' => $section->heading,
            'position' => $section->position,
            'included' => $section->included,
            'body' => $body = StudentAttendanceAbsences::body($section->key, $section->data, $section->body, $section->edited),
            // Structure for the preview; `body` stays the text the teacher
            // edits, and the textarea keeps showing exactly that.
            'blocks' => $this->documents->blocks($body),
            'edited' => $section->edited,
            'can_restore' => $section->canRestore(),
            'has_content' => $section->hasContent(),
            'sources' => $section->sources ?? [],
            'data' => StudentAttendanceAbsences::withTables($section->key, $section->data),
            // Per section, because the answer differs per section: an
            // identification block, a scope statement and a chronological
            // listing are not prose to be reworded, and one with no text yet has
            // nothing to reword (§34 of the IA brief).
            'can_rewrite' => $this->assistant->mayRewrite($report, $section),
            // Names in this section leave as «Aluno A» — said out loud on the
            // screen, because sending them has to be a decision somebody made
            // (§10).
            'may_name_students' => $this->mayNameStudents($report, $section),
        ])->all());
    }

    /**
     * Whether this section is one of the two that can put a name on a document.
     *
     * Read from the catalogue rather than by looking for names in the text: the
     * question is what the section IS ALLOWED to contain, not what it happens to
     * contain today.
     */
    protected function mayNameStudents(Report $report, ReportSection $section): bool
    {
        $key = SectionKey::tryFrom($section->key);

        if ($key === null) {
            return false;
        }

        return SectionCatalogue::find($report->type, $key)->mayNameStudents ?? false;
    }

    /**
     * Title, tone, the teacher's characterisation, and which sections print.
     *
     * The characterisation is stored whole rather than field by field: it is one
     * document, it is read whole, and its shape is versioned (§8).
     */
    public function update(Request $request, Report $report, UsageRecorder $usage): RedirectResponse
    {
        Gate::authorize('update', $report);

        $data = $request->validate([
            'title' => ['sometimes', 'string', 'max:200'],
            'tone' => ['sometimes', Rule::enum(ReportTone::class)],
            'teacher_input' => ['sometimes', 'array'],
            'teacher_input.behaviour' => ['nullable', Rule::enum(BehaviourRating::class)],
            'teacher_input.attitude' => ['nullable', Rule::enum(LearningAttitude::class)],
            'teacher_input.indicators' => ['nullable', 'array'],
            'teacher_input.indicators.*.indicator' => ['required', Rule::enum(ComplementaryIndicator::class)],
            'teacher_input.indicators.*.standing' => ['required', Rule::enum(IndicatorStanding::class)],
            'teacher_input.observation' => ['nullable', 'string', 'max:2000'],
            'teacher_input.planning' => ['nullable', 'array'],
            'teacher_input.planning.compliance' => ['nullable', Rule::enum(PlanningCompliance::class)],
            'teacher_input.planning.pending_content' => ['nullable', 'array'],
            'teacher_input.planning.pending_content.*' => ['string', 'max:200'],
            'teacher_input.planning.postponed_content' => ['nullable', 'array'],
            'teacher_input.planning.postponed_content.*' => ['string', 'max:200'],
            'teacher_input.planning.reason' => ['nullable', 'string', 'max:500'],
            'teacher_input.planning.recovery_plan' => ['nullable', 'string', 'max:500'],
            'teacher_input.planning.note' => ['nullable', 'string', 'max:1000'],
            'teacher_input.final_note' => ['nullable', 'string', 'max:2000'],
            // E15-6: a nota de quem passa a turma. Texto livre do autor, cifrado em
            // repouso com o resto de `teacher_input`; nunca enviado a um motor de IA.
            'teacher_input.handover_note' => ['nullable', 'string', 'max:'.self::HANDOVER_NOTE_MAX],
            // §14: difficulties, and the strategies chosen against each one.
            'teacher_input.difficulties' => ['nullable', 'array'],
            'teacher_input.difficulties.*.code' => ['nullable', 'string', 'max:64'],
            'teacher_input.difficulties.*.label' => ['nullable', 'string', 'max:200'],
            'teacher_input.difficulties.*.domain' => ['nullable', 'string', 'max:120'],
            'teacher_input.difficulties.*.note' => ['nullable', 'string', 'max:500'],
            'teacher_input.difficulties.*.strategies' => ['nullable', 'array'],
            'teacher_input.difficulties.*.strategies.*.code' => ['nullable', 'string', 'max:64'],
            'teacher_input.difficulties.*.strategies.*.label' => ['nullable', 'string', 'max:200'],
            'teacher_input.difficulties.*.strategies.*.objective' => ['nullable', 'string', 'max:300'],
            // §57: the students the teacher flagged. Listing them is one
            // decision; letting the document name them is a separate one.
            'teacher_input.students_requiring_attention' => ['nullable', 'array'],
            'teacher_input.students_requiring_attention.*.enrollment_id' => ['required', new BelongsToCurrentOrganizationSchoolEnrollment],
            'teacher_input.students_requiring_attention.*.note' => ['nullable', 'string', 'max:500'],
            'name_students' => ['sometimes', 'boolean'],
            // §50: revisable while the report is a draft. The policy above
            // already refuses `update` on a finalized report, so finalizing is
            // what closes this — there is no second rule to keep in step.
            'show_logo' => ['sometimes', 'boolean'],
        ]);

        // A chosen library entry becomes a COPY of its words, resolved here and
        // never looked up again: rewording the library next year must not
        // rewrite a report written this year (§33, §38).
        if (isset($data['teacher_input']['difficulties']) && is_array($data['teacher_input']['difficulties'])) {
            $data['teacher_input']['difficulties'] = $this->library
                ->resolveDifficulties($data['teacher_input']['difficulties']);
        }

        // O relatório e as suas secções antes de escrever, para só contar uma
        // edição que mudou mesmo alguma coisa (docs/usage-insights.md).
        $before = $usage->snapshot(fn (): array => UsageSnapshots::report($report->getKey()));

        $attributes = [];

        if (array_key_exists('title', $data)) {
            $attributes['title'] = $data['title'];
        }

        if (array_key_exists('tone', $data)) {
            $tone = ReportTone::from($data['tone']);

            // A tone the plan does not include is refused rather than applied
            // quietly — the server decides, not the form (§4).
            if ($this->capabilities->allowsTone($tone)) {
                $attributes['tone'] = $tone;
            }
        }

        if (array_key_exists('teacher_input', $data)) {
            $attributes['teacher_input'] = array_replace(
                $report->teacher_input ?? [],
                $data['teacher_input'],
            );
            $attributes['teacher_input_version'] = Report::CURRENT_TEACHER_INPUT_VERSION;
        }

        // Both options through ONE write. Two separate `array_replace` calls
        // against `$report->options` would each start from the stored value, so
        // a form sending both would save only the last one.
        $options = [];

        foreach (['name_students', 'show_logo'] as $option) {
            if (array_key_exists($option, $data)) {
                $options[$option] = (bool) $data[$option];
            }
        }

        if ($options !== []) {
            $attributes['options'] = array_replace($report->options ?? [], $options);
        }

        if ($attributes !== []) {
            $report->update($attributes);
        }

        // The teacher's answers are half the content of a pedagogical report,
        // so saving them regenerates — without touching any section they have
        // typed over themselves.
        if (array_key_exists('teacher_input', $data) || array_key_exists('name_students', $data)) {
            $this->composer->generate($report->fresh() ?? $report);
        }

        $after = $usage->snapshot(fn (): array => UsageSnapshots::report($report->getKey()));

        if ($usage->changed($before, $after)) {
            $usage->action(UsageEventType::ReportEdited, $report);
        }

        return back();
    }

    /** Regenerate every section that the teacher has not rewritten. */
    public function regenerate(Report $report, UsageRecorder $usage): RedirectResponse
    {
        Gate::authorize('update', $report);

        $before = $usage->snapshot(fn (): array => UsageSnapshots::report($report->getKey()));

        $this->composer->generate($report);

        $after = $usage->snapshot(fn (): array => UsageSnapshots::report($report->getKey()));

        if ($usage->changed($before, $after)) {
            $usage->action(UsageEventType::ReportEdited, $report);
        }

        return back();
    }

    /**
     * Finalize (§37). From here the report holds its own copy of everything it
     * said, and no later change to a grade or a logo rewrites it.
     */
    public function finalize(Report $report, FinalizeReport $finalizer, UsageRecorder $usage): RedirectResponse
    {
        Gate::authorize('finalize', $report);

        try {
            $finalizer->finalize($report, $this->user());
        } catch (ReportMomentException $exception) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $exception->getMessage()]);

            return back();
        }

        $usage->action(UsageEventType::ReportFinalized, $report);

        return back();
    }

    /**
     * «Atualizar para a versão em vigor» (M5): só um rascunho, só o autor — a mesma
     * regra de editar. O texto que o professor escreveu mantém-se.
     */
    public function updateMoment(Report $report, UpdateReportMoment $updater): RedirectResponse
    {
        Gate::authorize('update', $report);

        try {
            $updater->update($report, $this->user());
        } catch (ReportMomentException $exception) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $exception->getMessage()]);

            return back();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Relatório atualizado para a versão em vigor do momento.']);

        return back();
    }

    /**
     * Derive a new draft from this report (§31, §32). The original is never
     * touched — what comes out is the reader's own document.
     */
    public function derive(Request $request, Report $report, DeriveReport $deriver): RedirectResponse
    {
        Gate::authorize('derive', $report);

        $data = $request->validate([
            'academic_period_id' => ['nullable', new BelongsToCurrentOrganization(AcademicPeriod::class, 'id', fn ($query) => $query->whereIn('academic_year_id', AcademicYear::query()->forSchool()->select('academic_years.id')))],
            'interim_assessment_id' => ['nullable', new BelongsToCurrentOrganization(InterimAssessment::class, 'id', fn ($query) => $query->whereIn('class_id', SchoolClass::query()->inSchool()->select('classes.id')))],
            'moment' => ['nullable', 'string', 'max:40'],
        ]);

        $period = ($data['academic_period_id'] ?? null) === null
            ? null
            : AcademicPeriod::findOrFail((int) $data['academic_period_id']);

        $interim = ($data['interim_assessment_id'] ?? null) === null
            ? null
            : InterimAssessment::findOrFail((int) $data['interim_assessment_id']);

        $moment = $this->momentFrom($data['moment'] ?? null);

        if ($moment !== null && $moment->isInterim()) {
            $interim = $moment->interimAssessment;
            $moment = null;
        }

        if ($report->schoolClass !== null) {
            $this->guardBelongsToClass($report->schoolClass, $period, $interim);
        }

        // Uma passagem de testemunho deriva-se com o MESMO intervalo de datas: não tem
        // período nem avaliação intercalar a trocar. E só a deriva quem a poderia
        // preparar — quem leciona a turma sem ser observador.
        if ($report->isClassHandover()) {
            abort_if($report->schoolClass === null, 404);
            Gate::authorize('prepareHandover', $report->schoolClass);

            $period = null;
            $interim = null;
            $moment = null;
        }

        try {
            $draft = $deriver->derive($report, $this->user(), $period, $interim, moment: $moment);
        } catch (ReportMomentException $exception) {
            throw ValidationException::withMessages(['moment' => $exception->getMessage()]);
        }

        return redirect()->route('reports.show', $draft);
    }

    /**
     * The letterhead this page draws.
     *
     * A FINALIZED REPORT SHOWS ITS OWN, frozen at signature; a draft shows the
     * school's current one (§39).
     *
     * TWO THINGS ARE DECIDED HERE RATHER THAN TRUSTED FROM THE SNAPSHOT.
     *
     * The logo is shown only when this report asked for one — the question is
     * answered once, by `Report::showsLogo()`, so this screen cannot disagree
     * with the PDF or the .docx about it (§50). A document signed before the
     * option existed keeps whatever its own frozen letterhead carried; one that
     * carries no logo reserves no space for it.
     *
     * And the URL is rebuilt from the route rather than read from the document.
     * A frozen absolute address carried whatever APP_URL happened to be at
     * signature time: a report finalized on a local Herd and opened afterwards
     * on the school's own domain pointed at `http://lapis.test/…`, and the
     * browser drew a broken image where the letterhead should be.
     *
     * @return array<string, mixed>
     */
    protected function letterhead(Report $report): array
    {
        if (! $report->isFinalized()) {
            $identity = $this->identity->forCurrentOrganization();

            return [
                ...$identity,
                'has_logo' => $report->showsLogo() && $identity['has_logo'] === true,
                'logo_url' => $report->showsLogo() ? $identity['logo_url'] : null,
            ];
        }

        $identity = (array) data_get($report->document, 'identity', []);

        // Asked for AND actually frozen: a report whose teacher turned the
        // option on before the school had uploaded anything signed a letterhead
        // with no image in it, and there is nothing to serve.
        $showsLogo = $report->showsLogo() && $report->frozeALogo();

        return [
            ...$identity,
            'has_logo' => $showsLogo,
            'logo_url' => $showsLogo ? route('reports.logo', $report) : null,
        ];
    }

    /**
     * The logo frozen into a finalized report (§39).
     *
     * Served by an authorizing controller from the private disk, exactly as the
     * live one is: a file whose URL is its filename is a file anybody can
     * enumerate.
     */
    public function logo(Report $report): StreamedResponse
    {
        Gate::authorize('view', $report);

        // A report that does not print a logo has no logo to serve, even where
        // an older finalization left a copy behind (§50).
        abort_unless($report->showsLogo(), 404);

        $path = data_get($report->document, 'identity.logo_path');

        abort_if(! is_string($path), 404);

        $disk = Storage::disk(SchoolLogoService::DISK);

        abort_unless($disk->exists($path), 404);

        return $disk->response($path);
    }

    public function destroy(Report $report): RedirectResponse
    {
        Gate::authorize('delete', $report);

        $title = $report->title;
        $report->delete();

        $this->audit->record('report.deleted', null, $this->user(), summary: "Rascunho «{$title}» eliminado.");

        return redirect()->route('reports.index');
    }

    // ------------------------------------------------------------- helpers

    /**
     * @return array<string, mixed>
     */
    protected function payload(Report $report): array
    {
        return [
            'ulid' => $report->ulid,
            'title' => $report->title,
            'type' => $report->type->value,
            'type_label' => $report->type->label(),
            'status' => $report->status->value,
            'status_label' => $report->status->label(),
            'tone' => $report->tone->value,
            'scope_label' => $report->scope_label,
            'scope_kind' => $report->scope_kind->value,
            'subject_label' => $this->listing->row($report)['subject_label'],
            'teacher_input' => $report->teacher_input ?? [],
            'name_students' => $report->namesStudents(),
            'author' => $report->author?->name,
            'created_at' => $report->created_at->toIso8601String(),
            'updated_at' => $report->updated_at->toIso8601String(),
            'finalized_at' => $report->finalized_at?->toIso8601String(),
            'finalized_by' => $report->finalizer?->name,
            'based_on' => $report->basedOn === null || ! Gate::allows('view', $report->basedOn) ? null : [
                'ulid' => $report->basedOn->ulid,
                'title' => $report->basedOn->title,
            ],
            // E15-6: a passagem de testemunho tem um editor mais simples — sem tom, sem
            // caracterização, sem modelos e sem IA —, com a nota de quem passa a turma.
            'is_handover' => $report->isClassHandover(),
            'handover_note_max' => self::HANDOVER_NOTE_MAX,
        ];
    }

    /**
     * The vocabulary the characterisation step offers (§9, §10, §11, §18).
     *
     * Sent only when the plan includes the sections that use it — a Base
     * teacher is never shown a form whose answers nothing would print.
     *
     * @return array<string, mixed>|null
     */
    protected function characterisationOptions(Report $report): ?array
    {
        // WHICH QUESTIONS THIS REPORT WOULD ACTUALLY PRINT. A school-wide
        // report has no «comportamento da turma» section, so asking its author
        // to characterise one would be collecting an answer nothing uses — and
        // they would reasonably expect to see it in the document.
        $keys = array_map(
            fn ($definition) => $definition->key,
            $this->capabilities->sectionsFor($report->type),
        );

        $asks = fn (SectionKey $key): bool => in_array($key, $keys, strict: true);

        // A passagem de testemunho não pergunta nada disto: o único contributo do autor
        // é a nota, que tem o seu próprio campo.
        if ($report->isClassHandover()) {
            return ['available' => false, 'asks_planning' => false, 'planning' => []];
        }

        if (! $this->capabilities->allowsPedagogicalAnalysis()) {
            return [
                'available' => false,
                // Planning is Base: it is transcription, not analysis (§18).
                'asks_planning' => $asks(SectionKey::PlanningCompliance),
                'planning' => PlanningCompliance::options(),
            ];
        }

        return [
            'available' => true,
            'asks_behaviour' => $asks(SectionKey::BehaviourAttitude),
            'asks_difficulties' => $asks(SectionKey::Difficulties),
            'asks_attention' => $asks(SectionKey::StudentsRequiringAttention),
            'asks_planning' => $asks(SectionKey::PlanningCompliance),
            'behaviour' => BehaviourRating::options(),
            'attitude' => LearningAttitude::options(),
            'indicators' => ComplementaryIndicator::options(),
            'standings' => IndicatorStanding::options(),
            'planning' => PlanningCompliance::options(),
        ];
    }

    /**
     * The subject's domains, by name.
     *
     * @return list<string>
     */
    protected function domainsOf(Report $report): array
    {
        $subjectId = $report->schoolClass?->subject_id;

        if ($subjectId === null) {
            return [];
        }

        return array_values(Domain::query()
            ->where('subject_id', $subjectId)
            ->orderBy('name')
            ->pluck('name')
            ->all());
    }

    /**
     * The class roster, for the one section that may name a student.
     *
     * @return list<array<string, mixed>>
     */
    protected function rosterOf(Report $report): array
    {
        $class = $report->schoolClass;

        if ($class === null) {
            return [];
        }

        return array_values($class->activeEnrollments()
            ->with('student.identity')
            ->inClassOrder()
            ->get()
            ->map(fn (Enrollment $enrollment) => [
                'id' => $enrollment->id,
                'class_number' => $enrollment->class_number,
                'name' => optional($enrollment->student->identity)->display_name ?? '(sem identidade)',
            ])
            ->all());
    }

    /**
     * The year a Registos report belongs to.
     *
     * Taken from the chosen class when there is one, so the two can never
     * disagree; asked for explicitly only when the report spans every class.
     */
    protected function yearFor(?SchoolClass $class, mixed $yearId): AcademicYear
    {
        if ($class !== null) {
            return AcademicYear::query()->forSchool()->findOrFail((int) $class->academic_year_id);
        }

        abort_if($yearId === null, 422, 'Um relatório por registos precisa de um ano letivo.');

        return AcademicYear::query()->forSchool()->findOrFail((int) $yearId);
    }

    protected function requireClass(?SchoolClass $class): SchoolClass
    {
        abort_if($class === null, 422, 'Este tipo de relatório precisa de uma turma.');

        return $class;
    }

    protected function guardBelongsToClass(SchoolClass $class, ?AcademicPeriod $period, ?InterimAssessment $interim): void
    {
        if ($period !== null) {
            abort_if((int) $period->academic_year_id !== (int) $class->academic_year_id, 404);
        }

        if ($interim !== null) {
            abort_if((int) $interim->class_id !== (int) $class->id, 404);
        }
    }

    protected function enrollmentIn(SchoolClass $class, mixed $enrollmentId): Enrollment
    {
        abort_if($enrollmentId === null, 422, 'Um relatório individual precisa de um aluno.');

        $enrollment = Enrollment::findOrFail((int) $enrollmentId);

        abort_if((int) $enrollment->class_id !== (int) $class->id, 404);

        return $enrollment;
    }

    /**
     * The classes this teacher can build a report about — also the filter's
     * options, so the two can never offer different sets.
     *
     * @return list<array<string, mixed>>
     */
    protected function teachingClasses(): array
    {
        return array_values(SchoolClass::query()->inSchool()
            ->whereHas('teachers', fn ($query) => $query->whereKey($this->user()->getKey()))
            ->withExists(['teachers as writable' => fn ($teachers) => $teachers
                ->whereKey($this->user()->getKey())
                ->where('class_teachers.role', '!=', 'observer')])
            ->with(['subject', 'academicYear'])
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (SchoolClass $class) => [
                'id' => $class->id,
                'ulid' => $class->ulid,
                'label' => $class->label,
                'subject' => $class->subject->name,
                'academic_year' => $class->academicYear->label,
                // E15-6: só quem leciona a turma sem ser observador prepara a passagem
                // de testemunho; o formulário só oferece essas turmas para esse tipo.
                'can_handover' => (bool) $class->getAttribute('writable'),
            ])
            ->all());
    }

    protected function user(): User
    {
        /** @var User $user */
        $user = request()->user();

        return $user;
    }
}
