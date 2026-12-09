<?php

namespace App\Http\Controllers;

use App\Actions\Interventions\BulkChangeInterventionStatus;
use App\Actions\Interventions\ChangeInterventionStatus;
use App\Actions\Interventions\CreateIntervention;
use App\Http\Requests\StoreInterventionRequest;
use App\Http\Requests\UpdateInterventionRequest;
use App\Models\AcademicPeriod;
use App\Models\CatalogueFamily;
use App\Models\Domain;
use App\Models\Enrollment;
use App\Models\EvaluationAdaptationCode;
use App\Models\Intervention;
use App\Models\InterventionAdequacy;
use App\Models\InterventionContext;
use App\Models\InterventionDecision;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionEffectiveness;
use App\Models\InterventionImplementation;
use App\Models\InterventionOrigin;
use App\Models\InterventionPurpose;
use App\Models\InterventionReview;
use App\Models\InterventionStatus;
use App\Models\InterventionSupportMeasure;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\LegalMappingMode;
use App\Models\LegalMappingSource;
use App\Models\ReportLibraryEntry;
use App\Models\SchoolClass;
use App\Models\SupportMeasureCode;
use App\Models\SupportMeasureLevel;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Reporting\ReportLibraryProvider;
use App\Support\Interventions\InterventionAuditProperties;
use App\Support\Interventions\InterventionLegalFramework;
use App\Support\Interventions\LegalFrameworkResolver;
use App\Support\Interventions\LegalFrameworkVersionPayload;
use App\Support\Interventions\PedagogicalText;
use App\Support\Tenancy\CurrentOrganization;
use App\Support\Usage\UsageEventType;
use App\Support\Usage\UsageRecorder;
use App\Support\Usage\UsageSnapshots;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Interventions (§14): what the teacher DID, as opposed to the Registos module's
 * record of what the teacher OBSERVED. Never part of the calculation (§14.3).
 *
 * The whole point of the module is that registering one is fast: pick who, pick
 * the type, done. Everything else — duration, status, legal framing,
 * effectiveness — is optional and stays out of the way until asked for.
 */
class InterventionController extends Controller
{
    public function __construct(
        protected LegalFrameworkResolver $frameworks,
        protected ReportLibraryProvider $library,
        protected AuditLog $audit,
        protected CreateIntervention $creator,
    ) {}

    /**
     * The teacher's reasoning, resolved into what will be KEPT.
     *
     * THE LIBRARY IS COPIED, NOT REFERENCED. Exactly as Relatórios already does
     * it: a chosen entry's own words are read from the library now and stored on
     * the intervention, so rewording it next September leaves this February's
     * intervention saying what the teacher chose in February. The code travels
     * beside the words, so provenance survives too (§56, §57).
     *
     * A CODE THAT NAMES NOTHING IS NOT A CODE. If the library has no such entry
     * — another organization's, or one since removed — the code is dropped and
     * whatever the teacher typed is kept. Storing an unresolvable pointer would
     * be storing a claim about an entry nobody can read.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, string|null>
     */
    protected function resolveReasoning(array $validated): array
    {
        $motive = $this->fromLibrary(
            ReportLibraryEntry::KIND_DIFFICULTY,
            $validated['motive_code'] ?? null,
            $validated['motive_label'] ?? null,
        );

        $strategy = $this->fromLibrary(
            ReportLibraryEntry::KIND_STRATEGY,
            $validated['strategy_code'] ?? null,
            $validated['strategy_label'] ?? null,
        );

        $objective = is_string($validated['objective'] ?? null) ? trim($validated['objective']) : '';

        return [
            'motive_code' => $motive['code'],
            'motive_label' => $motive['label'],
            'strategy_code' => $strategy['code'],
            'strategy_label' => $strategy['label'],
            // Free text, always. A library objective may be suggested and then
            // edited, and what is kept is what was applied (§55).
            'objective' => $objective === '' ? null : $objective,
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    protected function resolvePurpose(array $validated): ?InterventionPurpose
    {
        $purpose = $validated['purpose'] ?? null;

        return $purpose === null ? null : InterventionPurpose::from($purpose);
    }

    /**
     * Free text, trimmed, empty means «not recorded» rather than an empty
     * string sitting in the column — the same reading `objective` already
     * gets in resolveReasoning().
     */
    protected function resolveFreeText(?string $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : $value;
    }

    /**
     * @return array{code: string|null, label: string|null}
     */
    protected function fromLibrary(string $kind, ?string $code, ?string $typed): array
    {
        $typed = is_string($typed) ? trim($typed) : '';

        if (is_string($code) && $code !== '') {
            $entry = ReportLibraryEntry::query()->ofKind($kind)->where('code', $code)->first();

            if ($entry !== null) {
                return ['code' => $entry->code, 'label' => $entry->label];
            }
        }

        // The teacher's own words, with no code: a formulation the library does
        // not have is still a formulation, and the module has to work for a
        // school that never seeded one (§53, §54, §74).
        return ['code' => null, 'label' => $typed === '' ? null : $typed];
    }

    /**
     * The framework that applies to an intervention: the current
     * organization's jurisdiction, read at the intervention's own date.
     *
     * The date is always `started_on` and never today, so editing a 2026
     * intervention in 2027 keeps reading it under the regime in force when it
     * happened.
     */
    protected function frameworkFor(CarbonInterface $date): InterventionLegalFramework
    {
        return $this->frameworks->for(app(CurrentOrganization::class)->get(), $date);
    }

    public function index(): Response
    {
        $classes = SchoolClass::query()
            ->whereHas('teachers', fn ($query) => $query->whereKey($this->user()->getKey()))
            ->with(['subject', 'academicYear'])
            ->withCount('interventions')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (SchoolClass $class) => [
                'ulid' => $class->ulid,
                'label' => $class->label,
                'subject' => $class->subject->name,
                'academic_year' => $class->academicYear->label,
                'interventions_count' => $class->interventions_count,
            ]);

        return Inertia::render('interventions/Index', ['classes' => $classes]);
    }

    public function show(Request $request, SchoolClass $class, BulkChangeInterventionStatus $bulkPreview): Response
    {
        Gate::authorize('view', $class);

        $filters = $request->validate([
            'enrollment_id' => ['nullable', 'integer'],
            'intervention_type' => ['nullable', Rule::enum(InterventionType::class)],
            'context' => ['nullable', Rule::enum(InterventionContext::class)],
            'domain_id' => ['nullable', 'integer'],
            'period_id' => ['nullable', 'integer'],
            // Not the 'boolean' rule: it accepts only 1/0, and a query string
            // built by the front end carries "true"/"false". Spelling out both
            // forms keeps the filter working without silently accepting junk.
            'available_for_reports' => ['nullable', Rule::in(['0', '1', 'true', 'false'])],
            'support_measure_level' => ['nullable', Rule::enum(SupportMeasureLevel::class)],
            'status' => ['nullable', Rule::enum(InterventionStatus::class)],
            // «A acompanhar»: the ones whose own review date has arrived (§37).
            'needs_review' => ['nullable', Rule::in(['0', '1', 'true', 'false'])],
        ]);

        $period = ($filters['period_id'] ?? null) !== null
            ? AcademicPeriod::where('academic_year_id', $class->academic_year_id)->whereKey((int) $filters['period_id'])->first()
            : null;

        // The framework offered by the FORM, for interventions about to be
        // created: today's date is the right one here because a new
        // intervention defaults to today. Each listed intervention is presented
        // under the framework of its own started_on (see presentIntervention).
        $framework = $this->frameworkFor(Carbon::now());

        $interventions = Intervention::query()
            ->forClass($class->id)
            ->when($filters['enrollment_id'] ?? null, fn ($query, $enrollmentId) => $query->forEnrollment((int) $enrollmentId))
            ->when($filters['intervention_type'] ?? null, fn ($query, $type) => $query->where('intervention_type', $type))
            ->when($filters['context'] ?? null, fn ($query, $context) => $query->byContext(InterventionContext::from($context)))
            ->when($filters['domain_id'] ?? null, fn ($query, $domainId) => $query->byDomain((int) $domainId))
            ->when($period, fn ($query, $academicPeriod) => $query->inPeriod($academicPeriod))
            // filter_var, not a (bool) cast: the value arrives from a query
            // string, and (bool) "false" is true — which would silently invert
            // this filter for anyone asking for the non-available ones.
            ->when(($filters['available_for_reports'] ?? null) !== null,
                fn ($query) => $query->where(
                    'available_for_reports',
                    filter_var($filters['available_for_reports'], FILTER_VALIDATE_BOOLEAN),
                ))
            ->when($filters['support_measure_level'] ?? null,
                fn ($query, $level) => $query->bySupportMeasureLevel(SupportMeasureLevel::from($level)))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when(filter_var($filters['needs_review'] ?? null, FILTER_VALIDATE_BOOLEAN),
                fn ($query) => $query->needingReview())
            // Eager-loaded in one go: the list presents participants, the
            // domain and the follow-up history for every row, and a page that
            // asked per intervention would be a query per row (§78).
            ->with(['participants.student.identity', 'domain', 'reviews', 'creator', 'supportMeasures'])
            ->orderByDesc('started_on')
            ->orderByDesc('id')
            ->limit(200)
            ->get()
            ->map(fn (Intervention $intervention) => $this->presentIntervention($intervention));

        return Inertia::render('interventions/Show', [
            'schoolClass' => ['ulid' => $class->ulid, 'label' => $class->label, 'subject' => $class->subject->name],
            // EVERYONE WHO WAS EVER ON THIS ROLL, because the list also feeds
            // the filter and the edit form: an intervention recorded in
            // November belongs to the students of November, and neither
            // finding it nor correcting it may depend on them still being here.
            'enrollments' => $class->enrollments()->with('student.identity')->inClassOrder()->get()
                ->map(fn (Enrollment $enrollment) => [
                    'id' => $enrollment->id,
                    'name' => optional($enrollment->student->identity)->display_name ?? '(sem identidade)',
                ]),
            // The class as it stands — the only students a NEW intervention may
            // name. The form picks from this one and falls back to the list
            // above only for participants an intervention already has (§3.1).
            'activeEnrollmentIds' => $class->activeEnrollments()->pluck('id'),
            'domains' => Domain::where('subject_id', $class->subject_id)->orderBy('name')->get(['id', 'name']),
            'periods' => AcademicPeriod::where('academic_year_id', $class->academic_year_id)
                ->orderBy('sequence')->get(['id', 'label']),
            'types' => InterventionType::catalogue($framework),
            'contexts' => array_map(
                fn (InterventionContext $context) => ['value' => $context->value, 'label' => $context->label()],
                InterventionContext::cases(),
            ),
            'domainRelations' => array_map(
                fn (InterventionDomainRelation $relation) => ['value' => $relation->value, 'label' => $relation->label()],
                InterventionDomainRelation::cases(),
            ),
            'targetTypes' => array_map(
                fn (InterventionTargetType $target) => ['value' => $target->value, 'label' => $target->label()],
                InterventionTargetType::cases(),
            ),
            // Always present, possibly empty: the UI's contract keeps the same
            // shape in every jurisdiction, so a page never breaks over a
            // missing property — with no framework it simply has nothing to
            // render, and never borrows another country's taxonomy.
            // The version of the law the page is speaking in, named on screen
            // so a teacher can see which regime framed what they are reading —
            // and so the day a second version exists, the page says which.
            'legalFramework' => $framework->hasLegalTaxonomy() ? [
                'code' => $framework->code(),
                'title' => $framework->title(),
                'legal_reference' => $framework->legalReference(),
                'status' => $framework->status()->value,
                'valid_from' => $framework->validFrom()?->toDateString(),
                'valid_until' => $framework->validUntil()?->toDateString(),
            ] : null,
            'catalogueFamilies' => array_map(
                fn (CatalogueFamily $family) => [
                    'value' => $family->value,
                    'label' => $family->label(),
                    'may_carry_measure_level' => $family->mayCarryMeasureLevel(),
                ],
                CatalogueFamily::cases(),
            ),
            'supportMeasureLevels' => $framework->supportMeasureLevels(),
            'evaluationAdaptations' => $framework->evaluationAdaptations(),
            // EVERY VERSION THAT CAN APPLY, not just today's. The form offers
            // the catalogue of whichever one the start date falls in, so a
            // measure planned for January 2027 is framed by the 2027 wording
            // while today's list is still the 2026 one — and a date moved
            // across the boundary re-offers the right list. Which list is a
            // function of the date, decided here; the client only compares a
            // date with the window written below.
            'legalFrameworkVersions' => array_map(
                fn (InterventionLegalFramework $version) => LegalFrameworkVersionPayload::for($version, withTypes: true),
                $this->frameworks->versionsFor(app(CurrentOrganization::class)->get()),
            ),
            'effectivenessOptions' => InterventionEffectiveness::options(),
            'implementationOptions' => InterventionImplementation::options(),
            'adequacyOptions' => InterventionAdequacy::options(),
            'decisionOptions' => InterventionDecision::options(),
            'statusOptions' => InterventionStatus::options(),
            // Recuperação / Consolidação / Melhoria (§8) — a real, equally
            // weighted choice of three, never pre-selected: null means «não
            // especificada» and stays null until the teacher picks one.
            'purposeOptions' => InterventionPurpose::options(),
            // THE SAME LIBRARY RELATÓRIOS USES, not a second one. A difficulty
            // carries the strategies that answer IT, and each strategy states
            // the objective it serves — which is what lets the form suggest
            // without anything being inferred (§8, §12, §13, §49).
            //
            // Possibly empty, and the module works either way: a school that
            // never seeded a library types its own words (§74).
            'library' => [
                'difficulties' => $this->library->difficulties($class->subject_id),
                'strategies' => $this->library->strategiesByDifficulty(),
            ],
            'filters' => $filters,
            'interventions' => $interventions,
            // O que cada operação em lote tocaria AGORA, na turma inteira — nunca
            // na lista filtrada. É uma fotografia para o diálogo de confirmação;
            // a execução recalcula tudo no servidor (ver bulkStatus()).
            'bulkStatus' => $this->bulkStatusPreview($class, $bulkPreview),
            // Arriving from a student's page: the class is in the URL and the
            // student is named here, so the form opens on them (§17).
            'prefill' => $this->prefillFrom($request, $class),
            // Where «Voltar»/«Concluir» take the teacher back to (navigation
            // only — never trusted from an arbitrary URL, see backTo()).
            'backTo' => $this->backTo($request, $class),
        ]);
    }

    /**
     * @return array<string, array{from: string, to: string, measures: int, enrollment_ids: list<int>}>
     */
    protected function bulkStatusPreview(SchoolClass $class, BulkChangeInterventionStatus $bulk): array
    {
        $preview = [];

        foreach (array_keys(BulkChangeInterventionStatus::TRANSITIONS) as $value) {
            $from = InterventionStatus::from($value);

            $preview[$value] = [
                'from' => $from->value,
                'to' => BulkChangeInterventionStatus::targetOf($from)->value,
                ...$bulk->preview($class, $from),
            ];
        }

        return $preview;
    }

    /**
     * Opening the form on somebody, when the link said who (§17).
     *
     * VALIDATED AGAINST THE CLASS AS IT STANDS, and silently ignored otherwise.
     * A query parameter is a suggestion from a link, not an instruction: an
     * enrolment from another class, or one that has since left, simply does not
     * prefill — the page still opens, on nobody in particular, rather than
     * refusing to load or naming somebody who should not be named in a new
     * record (§19, §20).
     *
     * ALSO CARRIES A SUGGESTED STRATEGY, when Acompanhamento do Aluno's
     * «Adicionar estratégia» / «Adaptar sugestão» sent one (§13 of the AI
     * brief). Only read alongside a resolved `aluno` — the same reasoning
     * that already governs the rest of this method: a suggestion arriving
     * with nobody it is about is not opened on anybody.
     *
     * @return array<string, mixed>|null
     */
    protected function prefillFrom(Request $request, SchoolClass $class): ?array
    {
        $ulid = $request->query('aluno');

        if (! is_string($ulid) || $ulid === '') {
            return null;
        }

        $enrollment = $class->activeEnrollments()->where('ulid', $ulid)->first();

        if ($enrollment === null) {
            return null;
        }

        $domainId = filter_var($request->query('dominio'), FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
        $domain = $domainId === null
            ? null
            : Domain::query()
                ->where('subject_id', $class->subject_id)
                ->whereKey($domainId)
                ->first();

        return [
            'target_type' => InterventionTargetType::Student->value,
            'enrollment_ids' => [$enrollment->id],
            'name' => optional($enrollment->student->identity)->display_name,
            'domain_relation' => $domain === null
                ? InterventionDomainRelation::None->value
                : InterventionDomainRelation::Specific->value,
            'domain_id' => $domain?->getKey(),
            'suggestion' => [
                'motive_label' => $this->queryText($request, 'motivo', 300),
                'strategy_label' => $this->queryText($request, 'estrategia', 300),
                'objective' => $this->queryText($request, 'objetivo', 1000),
                'description' => $this->queryText($request, 'aplicacao', 5000),
                'purpose' => InterventionPurpose::tryFrom((string) $request->query('finalidade'))?->value,
                'frequency' => $this->queryText($request, 'frequencia', 200),
                'tracking_indicator' => $this->queryText($request, 'indicador', 300),
                'review_suggestion' => $this->queryText($request, 'revisao', 500),
            ],
        ];
    }

    /**
     * WHERE «VOLTAR»/«CONCLUIR» LEAD.
     *
     * The teacher's place of origin is never taken from an arbitrary URL: it is
     * resolved to a known route plus a model this teacher is authorised to see,
     * the same discipline `prefillFrom()` already applies to `?aluno=`. Arriving
     * with a valid `aluno` — which is exactly the shape the student page's
     * "Adicionar estratégia" link sends — sends the teacher back to that
     * student. Anything else, including a bogus or unauthorised `aluno`, falls
     * back to the class list (`interventions.index`): never a dead end, and
     * never a page this teacher could not already reach.
     *
     * @return array{label: string, href: string}
     */
    protected function backTo(Request $request, SchoolClass $class): array
    {
        $ulid = $request->query('aluno');

        if (is_string($ulid) && $ulid !== '') {
            $enrollment = $class->activeEnrollments()->where('ulid', $ulid)->first();

            if ($enrollment !== null) {
                return [
                    'label' => __('Voltar ao aluno'),
                    'href' => route('student-progress.student', ['class' => $class->ulid, 'enrollment' => $enrollment->ulid]),
                ];
            }
        }

        return [
            'label' => __('Voltar'),
            'href' => route('interventions.index'),
        ];
    }

    /**
     * A query string value, trimmed and capped — never trusted at whatever
     * length it arrives at, exactly like every other free-text field this
     * controller validates.
     */
    protected function queryText(Request $request, string $key, int $max): ?string
    {
        $value = $request->query($key);

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    public function store(StoreInterventionRequest $request, SchoolClass $class, UsageRecorder $usage): RedirectResponse
    {
        Gate::authorize('update', $class);

        $validated = $this->validatePayload($request, isCreate: true);
        /** @var list<string> $typeValues */
        $typeValues = $validated['intervention_types'];
        $types = array_map(InterventionType::from(...), $typeValues);
        $this->guardCrossReferences($class, $validated, isNew: true);

        // Resolved at the intervention's own date, not today's.
        $framework = $this->frameworkFor(Carbon::parse($validated['started_on']));
        $reasoning = $this->resolveReasoning($validated);
        $batchUlid = count($types) > 1 ? (string) Str::ulid() : null;

        $interventions = DB::transaction(function () use ($class, $validated, $types, $framework, $reasoning, $batchUlid): array {
            $participantIds = $validated['enrollment_ids'] ?? [];
            $created = [];

            foreach ($types as $type) {
                $framing = $this->resolveLegalFraming($framework, $type, $validated);

                $intervention = $this->creator->create(
                    class: $class,
                    attributes: [
                        'created_batch_ulid' => $batchUlid,
                        ...$reasoning,
                        'review_on' => $validated['review_on'] ?? null,
                        'expected_end_on' => $validated['expected_end_on'] ?? null,
                        'purpose' => $this->resolvePurpose($validated),
                        'frequency' => $this->resolveFreeText($validated['frequency'] ?? null),
                        'tracking_indicator' => $this->resolveFreeText($validated['tracking_indicator'] ?? null),
                        'enrollment_id' => $validated['target_type'] === InterventionTargetType::Student->value
                            ? $participantIds[0]
                            : null,
                        'domain_id' => $validated['domain_relation'] === InterventionDomainRelation::Specific->value
                            ? $validated['domain_id']
                            : null,
                        'target_type' => $validated['target_type'],
                        'intervention_type' => $type,
                        'domain_relation' => $validated['domain_relation'],
                        'title' => $reasoning['strategy_label'] ?? $type->label(),
                        // The designation stamped at write time. `title` cannot
                        // serve as this snapshot: it holds the strategy's label
                        // whenever the teacher picked one from the library.
                        'intervention_type_label' => $type->label(),
                        'description' => $validated['description'] ?? null,
                        'description_source' => InterventionDescriptionSource::Manual,
                        'status' => InterventionStatus::New,
                        'started_on' => $validated['started_on'],
                        'available_for_reports' => $validated['available_for_reports'] ?? true,
                        'include_in_report' => $validated['available_for_reports'] ?? true,
                        ...$framing,
                    ],
                    // The pairs to write are decided by syncSupportMeasures()
                    // below, which also has to handle an EDIT's existing rows —
                    // so, for creation too, it stays the one place that decides
                    // them, and this call writes none of its own.
                    supportMeasures: [],
                    participantIds: $participantIds,
                    createdBy: $this->user(),
                );

                $this->syncSupportMeasures($intervention, $validated, $framing);
                $created[] = $intervention;
            }

            return $created;
        });

        foreach ($interventions as $intervention) {
            $this->record('intervention.created', $intervention, ['created_batch_ulid' => $batchUlid]);
        }

        // Uma ação com N medidas criadas (um pedido com vários tipos), nunca N.
        $usage->action(
            UsageEventType::InterventionCreated,
            $batchUlid !== null ? 'batch:'.$batchUlid : $interventions[0],
            count($interventions),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => count($interventions) === 1
            ? __('Intervenção registada.')
            : __(':count medidas pedagógicas registadas.', ['count' => count($interventions)])]);

        return back();
    }

    /**
     * The trail (§83, §84).
     *
     * IDS AND SHAPE, NEVER THE WORDS. A follow-up may say that a child is
     * struggling at home; copying that sentence into a second table would double
     * the number of places it has to be protected, for no gain an auditor could
     * use. What is recorded is that something happened, to which intervention,
     * by whom, and — where it is a decision rather than prose — what was
     * decided.
     *
     * @param  array<string, mixed>  $properties
     */
    protected function record(string $event, Intervention $intervention, array $properties = []): void
    {
        $this->audit->record(
            $event,
            $intervention,
            $this->user(),
            summary: __('Intervenção «:title» — :class', [
                'title' => $intervention->displayTitle(),
                'class' => $intervention->schoolClass->label,
            ]),
            properties: [
                ...$properties,
                ...InterventionAuditProperties::base($intervention),
            ],
        );
    }

    /**
     * A full edit. Status changes keep their own lighter endpoint below, so the
     * quick "Concluir" action does not have to resend the whole record.
     */
    public function update(UpdateInterventionRequest $request, Intervention $intervention, UsageRecorder $usage): RedirectResponse
    {
        $class = $intervention->schoolClass;
        Gate::authorize('update', $class);

        $validated = $this->validatePayload($request, existing: $intervention);
        $type = InterventionType::from($validated['intervention_type']);
        $this->guardCrossReferences($class, $validated);

        // The submitted started_on, not today: an intervention edited years
        // later is still read under the law in force when it happened.
        $framework = $this->frameworkFor(Carbon::parse($validated['started_on']));
        $this->guardFrameworkBoundary($intervention, $framework, $validated);
        $this->guardLegalFramingConflict($framework, $intervention, $type, $validated);

        $framing = $this->resolveLegalFraming($framework, $type, $validated, $intervention);

        $reasoning = $this->resolveReasoning($validated);

        // Captured before fill() overwrites them: whether the type is actually
        // changing, and whether the label on file was ever derived from the
        // OLD type in the first place.
        $previousType = $intervention->intervention_type;
        $previousLabel = $intervention->intervention_type_label;
        $typeChanged = $previousType !== $type;
        $labelWasTypeDerived = $previousType !== null && $previousLabel === $previousType->label();

        $before = $usage->snapshot(fn (): array => UsageSnapshots::intervention($intervention->getKey()));

        DB::transaction(function () use ($intervention, $validated, $type, $framing, $reasoning, $typeChanged, $labelWasTypeDerived, $previousLabel): void {
            $participantIds = $validated['enrollment_ids'] ?? [];

            $intervention->fill([
                ...$reasoning,
                'review_on' => $validated['review_on'] ?? null,
                'expected_end_on' => $validated['expected_end_on'] ?? null,
                'purpose' => $this->resolvePurpose($validated),
                'frequency' => $this->resolveFreeText($validated['frequency'] ?? null),
                'tracking_indicator' => $this->resolveFreeText($validated['tracking_indicator'] ?? null),
                'enrollment_id' => $validated['target_type'] === InterventionTargetType::Student->value
                    ? $participantIds[0]
                    : null,
                'domain_id' => $validated['domain_relation'] === InterventionDomainRelation::Specific->value
                    ? $validated['domain_id']
                    : null,
                'target_type' => $validated['target_type'],
                'intervention_type' => $type,
                'domain_relation' => $validated['domain_relation'],
                'title' => $reasoning['strategy_label'] ?? $type->label(),
                // Re-stamped on update ONLY when the TYPE actually changed, or
                // when the label on file was never anything but the OLD type's
                // own label to begin with. What this did not anticipate: an
                // import stamps `intervention_type = Other` with the REAL
                // measure name in `intervention_type_label` (no same-named
                // type exists for several SupportMeasureCode cases — see
                // ApplyCharacterisationImport). Unconditionally re-stamping
                // here silently renamed that measure to "Outro" the moment a
                // teacher saved an otherwise-unrelated edit, because the edit
                // form can only round-trip `intervention_type = other`. A
                // label that came from a measure, not from the type, must
                // survive an edit that leaves the type alone.
                'intervention_type_label' => ($typeChanged || $labelWasTypeDerived) ? $type->label() : $previousLabel,
                'description' => $validated['description'] ?? null,
                'started_on' => $validated['started_on'],
                'available_for_reports' => $validated['available_for_reports'] ?? true,
                'include_in_report' => $validated['available_for_reports'] ?? true,
                ...$framing,
            ])->save();

            $intervention->participants()->sync($participantIds);
            $this->syncSupportMeasures($intervention, $validated, $framing);
        });

        $this->record('intervention.updated', $intervention->refresh());

        $after = $usage->snapshot(fn (): array => UsageSnapshots::intervention($intervention->getKey()));

        if ($usage->changed($before, $after)) {
            $usage->action(UsageEventType::InterventionUpdated, $intervention);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Intervenção atualizada.')]);

        return back();
    }

    /**
     * The lifecycle, kept from the original module: an intervention may be
     * one-off (registered and never touched again) or followed over time. This
     * is deliberately a separate, optional action — never part of registering.
     */
    public function updateStatus(Request $request, Intervention $intervention, UsageRecorder $usage, ChangeInterventionStatus $changer): RedirectResponse
    {
        Gate::authorize('update', $intervention->schoolClass);

        $validated = $request->validate([
            'status' => ['required', Rule::enum(InterventionStatus::class)],
            // Offered when concluding, never required: a teacher who cannot yet
            // say what they observed concludes «sem avaliação registada», which
            // is an honest answer and the only alternative to inventing one
            // (§43). Só os valores que uma revisão nova pode escolher: «necessita
            // de reformulação» passou a ser uma decisão (ver InterventionDecision).
            'effectiveness' => ['nullable', Rule::enum(InterventionEffectiveness::class)->only(InterventionEffectiveness::selectable())],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $status = InterventionStatus::from($validated['status']);
        $was = $intervention->status;

        $before = $usage->snapshot(fn (): array => UsageSnapshots::intervention($intervention->getKey()));

        // O mecanismo vive em ChangeInterventionStatus, partilhado com o lote.
        DB::transaction(fn () => $changer->transition(
            $intervention,
            $status,
            $this->user(),
            $validated['effectiveness'] ?? null,
            $validated['notes'] ?? null,
        ));

        $changer->audit($intervention, $was, $status, $this->user());

        $after = $usage->snapshot(fn (): array => UsageSnapshots::intervention($intervention->getKey()));

        if ($usage->changed($before, $after)) {
            $usage->action(UsageEventType::InterventionUpdated, $intervention);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Estado atualizado.')]);

        return back();
    }

    /**
     * «Marcar todas como Em curso» / «Concluir todas as medidas»: o mesmo gesto
     * do botão individual, aplicado à turma inteira.
     *
     * A AUTORIZAÇÃO É A DO BOTÃO INDIVIDUAL — `update` sobre a turma — e o
     * módulo e o modo só de leitura vêm do mesmo grupo de rotas. O cliente diz
     * apenas QUAL das duas operações quer; que medidas e que alunos abrange é
     * recalculado aqui, nunca lido do pedido, e uma medida que entretanto
     * deixou de estar no estado de origem fica de fora (ver a Action).
     */
    public function bulkStatus(Request $request, SchoolClass $class, BulkChangeInterventionStatus $bulk, UsageRecorder $usage): RedirectResponse
    {
        Gate::authorize('update', $class);

        $validated = $request->validate([
            'from' => ['required', Rule::in(array_keys(BulkChangeInterventionStatus::TRANSITIONS))],
        ]);

        $from = InterventionStatus::from($validated['from']);
        $result = $bulk->apply($class, $from, $this->user());

        if ($result['changed'] > 0) {
            $usage->action(UsageEventType::InterventionUpdated, 'intervention-bulk-status:'.$class->ulid, changed: $result['changed'], created: 0);
        }

        $target = BulkChangeInterventionStatus::targetOf($from);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $result['changed'] === 0
                ? __('Nenhuma medida estava :state — nada foi alterado.', ['state' => mb_strtolower($from->label())])
                : ($target === InterventionStatus::Concluded
                    ? trans_choice('{1} 1 medida foi concluída.|[2,*] :count medidas foram concluídas.', $result['changed'])
                    : trans_choice('{1} 1 medida passou a em curso.|[2,*] :count medidas passaram a em curso.', $result['changed'])),
        ]);

        return back();
    }

    public function addReview(Request $request, Intervention $intervention, UsageRecorder $usage): RedirectResponse
    {
        Gate::authorize('update', $intervention->schoolClass);

        $validated = $request->validate([
            'reviewed_on' => ['required', 'date'],
            // Só os valores que uma revisão nova pode escolher; o legado
            // «necessita de reformulação» continua legível nas antigas e é
            // agora a DECISÃO «reformular».
            'effectiveness' => ['nullable', Rule::enum(InterventionEffectiveness::class)->only(InterventionEffectiveness::selectable())],
            // Observação, implementação, adequação e decisão são independentes e
            // todos opcionais: uma revisão rápida continua a ser só a data.
            'implementation' => ['nullable', Rule::enum(InterventionImplementation::class)],
            'adequacy' => ['nullable', Rule::enum(InterventionAdequacy::class)],
            'decision' => ['nullable', Rule::enum(InterventionDecision::class)],
            'notes' => ['nullable', 'string', 'max:2000'],
            // Recording what was observed is also the natural moment to decide
            // when to look again. Absent means «leave it as it was»; an explicit
            // empty string clears it.
            'review_on' => ['nullable', 'date'],
            'clear_review' => ['sometimes', 'boolean'],
        ]);

        // A decisão que não seja «manter» tem de ser fundamentada: o fundamento
        // é a nota desta revisão.
        $decision = isset($validated['decision']) ? InterventionDecision::from($validated['decision']) : null;

        if ($decision?->requiresGrounds() === true && trim((string) ($validated['notes'] ?? '')) === '') {
            throw ValidationException::withMessages([
                'notes' => __('Escreva o fundamento da decisão «:decision».', ['decision' => mb_strtolower($decision->label())]),
            ]);
        }

        $review = DB::transaction(function () use ($intervention, $validated): InterventionReview {
            $review = $intervention->reviews()->create([
                'reviewed_on' => $validated['reviewed_on'],
                'effectiveness' => $validated['effectiveness'] ?? null,
                'implementation' => $validated['implementation'] ?? null,
                'adequacy' => $validated['adequacy'] ?? null,
                'decision' => $validated['decision'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'reviewed_by' => $this->user()->getKey(),
            ]);

            if (($validated['clear_review'] ?? false) === true) {
                $intervention->forceFill(['review_on' => null])->save();
            } elseif (($validated['review_on'] ?? null) !== null) {
                $intervention->forceFill(['review_on' => $validated['review_on']])->save();
            }

            return $review;
        });

        // The rating is a decision and travels; the note is prose about a child
        // and does not (§84).
        $this->record('intervention.followup_added', $intervention->refresh(), [
            'reviewed_on' => $validated['reviewed_on'],
            'effectiveness' => $validated['effectiveness'] ?? null,
            'implementation' => $validated['implementation'] ?? null,
            'adequacy' => $validated['adequacy'] ?? null,
            'decision' => $validated['decision'] ?? null,
            'has_note' => ($validated['notes'] ?? null) !== null,
        ]);

        // Cada acompanhamento é um registo novo (não uma edição da medida).
        $usage->action(UsageEventType::InterventionFollowupAdded, $review);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Acompanhamento registado.')]);

        return back();
    }

    public function destroy(Intervention $intervention): RedirectResponse
    {
        Gate::authorize('update', $intervention->schoolClass);

        $intervention->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Intervenção removida.')]);

        return back();
    }

    public function destroyBatch(Intervention $intervention): RedirectResponse
    {
        Gate::authorize('update', $intervention->schoolClass);

        if ($intervention->created_batch_ulid === null) {
            throw ValidationException::withMessages(['batch' => __('Este registo não pertence a um lote.')]);
        }

        DB::transaction(function () use ($intervention): void {
            $batch = Intervention::query()
                ->where('created_batch_ulid', $intervention->created_batch_ulid)
                ->lockForUpdate()
                ->get();

            foreach ($batch as $batchIntervention) {
                Gate::authorize('update', $batchIntervention->schoolClass);
                $this->record('intervention.deleted', $batchIntervention, [
                    'created_batch_ulid' => $intervention->created_batch_ulid,
                ]);
                $batchIntervention->delete();
            }
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Lote de medidas pedagógicas removido.')]);

        return back();
    }

    /**
     * @return array<string, mixed>
     */
    protected function validatePayload(Request $request, bool $isCreate = false, ?Intervention $existing = null): array
    {
        // Compatibility for existing API clients while the create form moves
        // to the plural contract. New clients always send intervention_types.
        if ($isCreate && ! $request->has('intervention_types') && $request->filled('intervention_type')) {
            $request->merge(['intervention_types' => [$request->input('intervention_type')]]);
            ($request->isJson() ? $request->json() : $request->request)->remove('intervention_type');
        }
        if (! $request->has('support_measures')
            && $request->filled('support_measure_level')
            && $request->filled('support_measure_code')) {
            $request->merge(['support_measures' => [[
                'level' => $request->input('support_measure_level'),
                'code' => $request->input('support_measure_code'),
            ]]]);
        }

        $domainRelation = $request->input('domain_relation');
        $type = $request->input('intervention_type');
        $types = $request->input('intervention_types', []);

        $validated = $request->validate([
            'target_type' => ['required', Rule::enum(InterventionTargetType::class)],
            // A class-wide intervention names nobody; a group needs at least
            // two, otherwise it is a student intervention wearing a group's
            // clothes. Counts are enforced by the enum so the rule lives in one
            // place.
            'enrollment_ids' => ['present', 'array'],
            'enrollment_ids.*' => ['integer'],
            'intervention_type' => $isCreate ? ['prohibited'] : ['required', Rule::enum(InterventionType::class)],
            'intervention_types' => [$isCreate ? 'required' : 'prohibited', 'array', 'min:1', 'max:10'],
            'intervention_types.*' => ['required', 'distinct', Rule::enum(InterventionType::class)],
            'domain_relation' => ['required', Rule::enum(InterventionDomainRelation::class)],
            'domain_id' => [
                Rule::requiredIf($domainRelation === InterventionDomainRelation::Specific->value),
                Rule::prohibitedIf($domainRelation !== InterventionDomainRelation::Specific->value),
                'nullable', 'integer',
            ],
            // «Outro» says nothing on its own, so it is the one type where the
            // teacher must write what was done (§8).
            'description' => [
                Rule::requiredIf($type === InterventionType::Other->value
                    || in_array(InterventionType::Other->value, is_array($types) ? $types : [], true)),
                'nullable', 'string', 'max:5000',
            ],
            'started_on' => ['required', 'date'],
            // «Fim previsto» / vigência até. Opcional; nunca fecha a medida por
            // si — só a assinala para rever depois da data (Intervention::validityEnded()).
            'expected_end_on' => ['nullable', 'date', 'after_or_equal:started_on'],
            // «Rever em». Never required — an intervention a teacher does not
            // plan to revisit is a complete intervention (§38).
            'review_on' => ['nullable', 'date'],
            // PORQUÊ, O QUÊ, PARA QUÊ. All optional: registering something small
            // has to stay as fast as it was (§5, §16). A code names a library
            // entry; the label is what the teacher saw when they picked it, and
            // is what gets kept (§56).
            'motive_code' => ['nullable', 'string', 'max:64'],
            'motive_label' => ['nullable', 'string', 'max:300'],
            'strategy_code' => ['nullable', 'string', 'max:64'],
            'strategy_label' => ['nullable', 'string', 'max:300'],
            'objective' => ['nullable', 'string', 'max:1000'],
            // Recuperação / Consolidação / Melhoria (§8). Never required: a
            // teacher who has not thought about the finalidade yet leaves it
            // unspecified rather than being forced to guess one.
            'purpose' => ['nullable', Rule::enum(InterventionPurpose::class)],
            'frequency' => ['nullable', 'string', 'max:200'],
            'tracking_indicator' => ['nullable', 'string', 'max:300'],
            'available_for_reports' => ['boolean'],
            // How the legal framing should be settled. Never the framing's
            // source — that is the server's to decide (see resolveLegalFraming).
            'legal_framing' => ['nullable', Rule::in(['auto', 'manual', 'none'])],
            'confirm_suggested_framing' => ['boolean'],
            'support_measures' => ['array'],
            // Nullable, not required: the level is DERIVED from the measure by
            // the framework in force on the intervention's own date, so asking
            // for it again is asking the teacher to restate something the law
            // already settled — and creates a second source of truth that can
            // disagree with the first (§13). Still accepted when sent, so older
            // clients and the import path keep working, and still checked for
            // coherence below rather than trusted.
            'support_measures.*.level' => ['nullable', Rule::enum(SupportMeasureLevel::class)],
            'support_measures.*.code' => ['required', Rule::enum(SupportMeasureCode::class)],
            'evaluation_adaptation_code' => ['nullable', Rule::enum(EvaluationAdaptationCode::class)],
        ], [], [
            'enrollment_ids' => __('alunos'),
        ]);

        // The framework that applies on the intervention's own date — the same
        // one that will frame it — so an inferred level is the level the law
        // gave that measure THEN, never the level it happens to have today.
        $framework = $this->frameworkFor(Carbon::parse($validated['started_on']));

        // Laravel builds validated() by walking the RULES, not the input, so a
        // nested array comes back keyed in the order its rule paths matched:
        // an entry carrying a `level` lands before one that omits it. Left
        // alone, that reorders the measures — and `$pairs[0]`, which becomes
        // the legacy first pair written back onto `interventions`, would stop
        // being the measure the teacher listed first. Sorting by key restores
        // the submitted order before anything reads it.
        if (isset($validated['support_measures'])) {
            ksort($validated['support_measures']);
            $validated['support_measures'] = array_values($validated['support_measures']);
        }

        $supportMeasurePairs = [];
        foreach ($validated['support_measures'] ?? [] as $index => $pair) {
            $code = SupportMeasureCode::from($pair['code']);

            // Keyed by code alone: the level is a function of the code, so two
            // entries with the same code are the same measure twice however
            // their levels were spelled. Checked first, so it still fires on a
            // measure whose level this regime cannot place.
            if (isset($supportMeasurePairs[$pair['code']])) {
                throw ValidationException::withMessages([
                    "support_measures.{$index}.code" => __('Esta medida de suporte já foi adicionada.'),
                ]);
            }
            $supportMeasurePairs[$pair['code']] = true;

            $level = $framework->hasLegalTaxonomy() ? $framework->levelFor($code) : null;

            if ($level === null) {
                // With no legal taxonomy — an organization in a jurisdiction
                // Lapispro has no framework for, or a record dated before the
                // regime existed — there is no law to place the measure, so
                // whatever level the record already carried is kept as-is.
                // Refusing here would make every EDIT of an existing
                // intervention impossible for those organizations: the form
                // resends the measures it loaded, and the page offers no
                // measures to remove them with.
                //
                // With a taxonomy that does not name this measure on this date
                // — it was revoked, never existed in this wording, or belongs
                // to a later one — the answer depends on whether the record
                // ALREADY holds it under this very wording:
                //   - it does: an edit that leaves the date inside the same
                //     wording keeps a measure the law has since stopped
                //     listing readable and editable, with the level it was
                //     recorded at. Nothing is asserted that the law does not
                //     say;
                //   - it does not: a NEW association with a measure this
                //     wording does not name is refused, with a message that
                //     says which date and which wording. This is what keeps a
                //     2027 measure from being filed under a 2018-only code,
                //     and a 2026 one under a measure that did not exist yet.
                if ($framework->hasLegalTaxonomy() && ! $this->alreadyHolds($existing, $code, $framework)) {
                    throw ValidationException::withMessages([
                        "support_measures.{$index}.code" => __('A medida «:measure» não existe no enquadramento legal aplicável a :date (:wording). Escolha uma das medidas desse enquadramento.', [
                            'measure' => $framework->measureLabel($code),
                            'date' => Carbon::parse($validated['started_on'])->format('d/m/Y'),
                            'wording' => $framework->wording(),
                        ]),
                    ]);
                }

                // `intervention_support_measures.support_measure_level` is NOT
                // NULL, so a submitted level is required here — and there
                // always is one in practice, because the only way to reach
                // this branch is by resending a measure a record already
                // holds, and the form resends its stored level with it. A
                // bare code with no level and no law to place it is a client
                // error, and says so rather than failing at the database.
                if (($pair['level'] ?? null) === null) {
                    throw ValidationException::withMessages([
                        "support_measures.{$index}.code" => __('Esta medida não tem nível no enquadramento legal aplicável à data de início. Indique o nível ou remova a medida.'),
                    ]);
                }

                $validated['support_measures'][$index]['level'] = $pair['level'];

                continue;
            }

            if (($pair['level'] ?? null) !== null && $level->value !== $pair['level']) {
                throw ValidationException::withMessages([
                    "support_measures.{$index}.code" => __('A medida não pertence ao nível selecionado.'),
                ]);
            }

            // Derived once, here, so everything downstream reads one value.
            $validated['support_measures'][$index]['level'] = $level->value;

        }

        if ($isCreate && count($validated['intervention_types']) > 1
            && (($validated['legal_framing'] ?? 'auto') === 'manual'
                || ($validated['confirm_suggested_framing'] ?? false))) {
            throw ValidationException::withMessages([
                'legal_framing' => __('Num lote, confirme o enquadramento depois em cada registo.'),
            ]);
        }

        return $validated;
    }

    /**
     * Everything the request claims must belong to the class the route names —
     * ids from the client are never taken on trust (§21).
     *
     * @param  array<string, mixed>  $validated
     */
    protected function guardCrossReferences(SchoolClass $class, array $validated, bool $isNew = false): void
    {
        $targetType = InterventionTargetType::from($validated['target_type']);
        /** @var list<int> $participantIds */
        $participantIds = array_values(array_unique($validated['enrollment_ids'] ?? []));

        if (! $targetType->acceptsParticipantCount(count($participantIds))) {
            throw ValidationException::withMessages([
                'enrollment_ids' => match ($targetType) {
                    InterventionTargetType::Student => __('Escolha exatamente um aluno.'),
                    InterventionTargetType::Group => __('Um grupo precisa de pelo menos dois alunos.'),
                    InterventionTargetType::SchoolClass => __('Uma intervenção de turma não seleciona alunos individuais.'),
                },
            ]);
        }

        if ($participantIds !== []) {
            // MEMBERSHIP IS CHECKED AGAINST EVERYONE WHO WAS EVER ON THIS ROLL.
            // An intervention recorded in November belongs to the students of
            // November, and editing it — to correct a date, a description, a
            // domain — must not fail because one of them has since moved class.
            $belonging = $class->enrollments()->whereKey($participantIds)->count();

            if ($belonging !== count($participantIds)) {
                throw ValidationException::withMessages([
                    'enrollment_ids' => __('Aluno inválido para esta turma.'),
                ]);
            }

            // A NEW record is about the class as it stands, so it may only name
            // students who are in it. Only on create: this must never be able
            // to reject an edit to something already recorded (§3.2, §3.3).
            if ($isNew && $class->activeEnrollments()->whereKey($participantIds)->count() !== count($participantIds)) {
                throw ValidationException::withMessages([
                    'enrollment_ids' => __('Um aluno que já não integra a turma não pode entrar num registo novo.'),
                ]);
            }
        }

        if (($validated['domain_id'] ?? null) !== null
            && ! Domain::where('subject_id', $class->subject_id)->whereKey($validated['domain_id'])->exists()) {
            throw ValidationException::withMessages([
                'domain_id' => __('Domínio inválido para esta disciplina.'),
            ]);
        }
    }

    /**
     * Whether the intervention being edited already carries `$code` AND would
     * still be read under `$framework` — the same wording it was recorded
     * under. A measure carried over a wording boundary is not «already held»:
     * it was framed by a different law.
     */
    protected function alreadyHolds(?Intervention $existing, SupportMeasureCode $code, InterventionLegalFramework $framework): bool
    {
        if ($existing === null) {
            return false;
        }

        $held = $existing->supportMeasures->contains(fn (InterventionSupportMeasure $measure) => $measure->support_measure_code === $code)
            || $existing->support_measure_code === $code;

        return $held && $this->frameworkFor($existing->started_on)->code() === $framework->code();
    }

    /**
     * An edit must never change which law framed a record.
     *
     * Moving the start date of an intervention that already carries a legal
     * framing across the boundary between two wordings would leave a framing
     * decided under one law stamped, and validated, under the other. There is
     * no honest automatic answer — keeping the framing asserts the old law on
     * a new date; recomputing it rewrites a decision the teacher took — so the
     * edit stops and says how to proceed: clear the framing, or record a new
     * measure with the date it really has.
     *
     * @param  array<string, mixed>  $validated
     */
    protected function guardFrameworkBoundary(Intervention $intervention, InterventionLegalFramework $framework, array $validated): void
    {
        $framed = $intervention->legal_mapping_source !== null
            || $intervention->evaluation_adaptation_code !== null
            || $intervention->supportMeasures->isNotEmpty();

        if (! $framed || ($validated['legal_framing'] ?? null) === 'none') {
            return;
        }

        $recorded = $this->frameworkFor($intervention->started_on);

        if ($recorded->code() === $framework->code()) {
            return;
        }

        throw ValidationException::withMessages([
            'started_on' => __('Esta medida foi enquadrada pelo regime «:recorded». A nova data de início pertence a outro regime («:applicable»), por isso o enquadramento registado deixaria de ser coerente. Remova o enquadramento («Remover enquadramento») ou registe uma nova medida com a data pretendida.', [
                'recorded' => $recorded->wording(),
                'applicable' => $framework->wording(),
            ]),
        ]);
    }

    /**
     * Changing the type must not quietly overwrite a framing the teacher chose
     * by hand. When the new type carries an unambiguous framing of its own that
     * disagrees with the stored manual one, the edit stops and asks (§20).
     *
     * @param  array<string, mixed>  $validated
     */
    protected function guardLegalFramingConflict(InterventionLegalFramework $framework, Intervention $intervention, InterventionType $type, array $validated): void
    {
        $typeChanged = $intervention->intervention_type !== $type;
        $storedIsManual = $intervention->legal_mapping_source === LegalMappingSource::Manual;
        $decisionProvided = ($validated['legal_framing'] ?? null) !== null;

        if (! $typeChanged || ! $storedIsManual || $decisionProvided) {
            return;
        }

        $mapping = $framework->mappingFor($type);

        if ($mapping->isAppliedAutomatically() && $mapping->measure !== $intervention->support_measure_code) {
            throw ValidationException::withMessages([
                'intervention_type' => __('Este tipo tem um enquadramento próprio que difere do que definiu manualmente. Confirme qual pretende manter na secção «Enquadramento pedagógico/legal».'),
            ]);
        }
    }

    /**
     * Turns the teacher's intent into the four stored framing columns.
     *
     * The source is decided here and never accepted from the client, because it
     * is what tells a future report whether a framing was the app's unambiguous
     * reading or a human decision. A contextual suggestion that nobody
     * confirmed is stored as nothing at all (§12.2) — it may be shown, but it
     * must never be readable later as if the teacher had agreed to it.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function resolveLegalFraming(InterventionLegalFramework $framework, InterventionType $type, array $validated, ?Intervention $existing = null): array
    {
        $none = [
            'support_measure_level' => null,
            'support_measure_code' => null,
            'evaluation_adaptation_code' => null,
            'legal_mapping_source' => null,
            'legal_framework_code' => null,
        ];

        // Stamped on every framing this method produces. Reading still resolves
        // the framework from started_on; the stamp is what makes a resolution
        // that drifts detectable rather than silent (§12).
        $frameworkCode = $framework->hasLegalTaxonomy() ? $framework->code() : null;

        $decision = $validated['legal_framing'] ?? null;

        // An edit that says nothing about framing keeps whatever was decided
        // before — silence is not a request to clear it. This covers a
        // confirmed suggestion as much as a hand-picked one: both are the
        // teacher's decision, and only the mode of arriving at it differs.
        //
        // The exception is a framing the system derived for a type that has
        // since changed: that one belonged to the old type and is recomputed.
        // A manual framing survives even then, because the teacher chose it
        // independently of the type — and guardLegalFramingConflict() has
        // already stopped the edit if the new type disagrees with it.
        if ($decision === null && $existing !== null && $existing->legal_mapping_source !== null) {
            $typeUnchanged = $existing->intervention_type === $type;

            if ($typeUnchanged || $existing->legal_mapping_source === LegalMappingSource::Manual) {
                return [
                    'support_measure_level' => $existing->support_measure_level,
                    'support_measure_code' => $existing->support_measure_code,
                    'evaluation_adaptation_code' => $existing->evaluation_adaptation_code,
                    'legal_mapping_source' => $existing->legal_mapping_source,
                    // The stamp the framing was decided under, kept as it was.
                    // Re-stamping a preserved framing with today's framework
                    // would be precisely the retroactive reinterpretation the
                    // stamp exists to prevent.
                    'legal_framework_code' => $existing->legal_framework_code,
                ];
            }
        }

        if ($decision === 'none') {
            return $none;
        }

        if ($decision === 'manual') {
            $firstSupportMeasure = ($validated['support_measures'] ?? [])[0] ?? null;
            $measure = ($firstSupportMeasure['code'] ?? null) !== null
                ? SupportMeasureCode::from($firstSupportMeasure['code'])
                : null;
            // The framework's answer first: validatePayload() has already
            // filled the level in from it, and the client's value — when there
            // was one — has already been checked against it.
            $level = $measure !== null
                ? $framework->levelFor($measure)
                : (($firstSupportMeasure['level'] ?? null) !== null
                    ? SupportMeasureLevel::from($firstSupportMeasure['level'])
                    : null);
            $adaptation = ($validated['evaluation_adaptation_code'] ?? null) !== null
                ? EvaluationAdaptationCode::from($validated['evaluation_adaptation_code'])
                : null;

            if ($level === null && $measure === null && $adaptation === null) {
                return $none;
            }

            return [
                'support_measure_level' => $level,
                'support_measure_code' => $measure,
                'evaluation_adaptation_code' => $adaptation,
                'legal_mapping_source' => LegalMappingSource::Manual,
                'legal_framework_code' => $frameworkCode,
            ];
        }

        // Automatic: only what the framework can assert on its own. With no
        // framework this is always LegalMapping::none(), so an organization in
        // an unsupported jurisdiction simply records no legal framing.
        $mapping = $framework->mappingFor($type);

        if ($mapping->isAppliedAutomatically()) {
            return [
                // Deliberately null for an assessment adaptation: using one
                // says nothing about the student's measure level (§12.3).
                'support_measure_level' => $mapping->level(),
                'support_measure_code' => $mapping->measure,
                'evaluation_adaptation_code' => $mapping->evaluationAdaptation,
                'legal_mapping_source' => LegalMappingSource::SystemDirect,
                'legal_framework_code' => $frameworkCode,
            ];
        }

        if ($mapping->mode === LegalMappingMode::Contextual
            && ($validated['confirm_suggested_framing'] ?? false)) {
            return [
                'support_measure_level' => $mapping->level(),
                'support_measure_code' => $mapping->measure,
                'evaluation_adaptation_code' => null,
                'legal_mapping_source' => LegalMappingSource::SystemSuggestedConfirmed,
                'legal_framework_code' => $frameworkCode,
            ];
        }

        return $none;
    }

    /**
     * Replaces the canonical set while keeping the legacy first pair readable.
     *
     * WHY THIS DIFFERS FROM `CreateIntervention::create()`, DELIBERATELY. Both
     * write `InterventionSupportMeasure` rows and stamp the parent, and it
     * would be one method if the two callers ever had the same inputs — they
     * do not:
     *  - `CreateIntervention::create()` is handed an `attributes` array in
     *    which `legal_framework_code` is ALWAYS already resolved by the
     *    caller (`resolveLegalFraming()` on the controller's store() path,
     *    the batch's own framework on the import path) — so it never needs a
     *    fallback of its own, and using `?? null` there is correct.
     *  - This method runs on an EDIT, where `$framing['legal_framing'] ===
     *    'none'` deliberately clears the intervention's OWN framing while the
     *    measures a teacher submitted must still be written with a stamp —
     *    see the comment on the `legal_framework_code` fallback below. That
     *    case has no equivalent at creation time, which is why the recompute
     *    from `frameworkFor()` lives only here.
     *  - This method ALSO re-writes the parent's `legal_mapping_source`
     *    (below), because an edit can change or clear that decision;
     *    `CreateIntervention::create()` never touches it — a fresh row's
     *    `legal_mapping_source` is set once, directly in `$attributes`, by
     *    whichever caller resolved the framing.
     * If a third caller ever needs this same replace-and-stamp behaviour,
     * that is the point to actually merge the two — not before, since forcing
     * it now would mean smuggling an EDIT-only fallback into a class whose
     * whole point is doing none of the caller's deciding for it.
     *
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $framing
     */
    protected function syncSupportMeasures(Intervention $intervention, array $validated, array $framing): void
    {
        $framework = $this->frameworkFor($intervention->started_on);
        $stampForMeasures = $framework->hasLegalTaxonomy() ? $framework->code() : null;

        if (! array_key_exists('support_measures', $validated) && $intervention->supportMeasures()->exists()) {
            return;
        }

        $pairs = $validated['support_measures'] ?? null;

        if ($pairs === null || ($pairs === [] && ($validated['legal_framing'] ?? null) !== 'manual')) {
            $pairs = ($framing['support_measure_level'] ?? null) !== null
                && ($framing['support_measure_code'] ?? null) !== null
                ? [[
                    'level' => $framing['support_measure_level'] instanceof SupportMeasureLevel
                        ? $framing['support_measure_level']->value : $framing['support_measure_level'],
                    'code' => $framing['support_measure_code'] instanceof SupportMeasureCode
                        ? $framing['support_measure_code']->value : $framing['support_measure_code'],
                ]]
                : [];
        }

        $intervention->supportMeasures()->delete();
        foreach ($pairs as $pair) {
            $intervention->supportMeasures()->create([
                'support_measure_level' => $pair['level'],
                'support_measure_code' => $pair['code'],
                'legal_mapping_source' => $framing['legal_mapping_source'] ?? LegalMappingSource::Manual,
                // A measure row always carries a stamp when there is a regime
                // to name. `legal_framing: 'none'` clears the intervention's
                // own framing but does NOT discard measures the teacher
                // submitted, so without this fallback the one row that does
                // hold a legal classification would be the one without a
                // stamp.
                'legal_framework_code' => $framing['legal_framework_code'] ?? $stampForMeasures,
            ]);
        }

        $first = $pairs[0] ?? null;
        $intervention->forceFill([
            'support_measure_level' => $first['level'] ?? null,
            'support_measure_code' => $first['code'] ?? null,
            'legal_mapping_source' => $first === null && ($framing['evaluation_adaptation_code'] ?? null) === null
                ? null
                : ($framing['legal_mapping_source'] ?? LegalMappingSource::Manual),
        ])->save();
    }

    /**
     * @return array<string, mixed>
     */
    protected function presentIntervention(Intervention $intervention): array
    {
        // The wording the record is READ under: its own start date, never
        // today. A 2026 measure shown in 2027 keeps naming the 2018 text.
        $framework = $this->frameworkFor($intervention->started_on);
        $taxonomy = $framework->hasLegalTaxonomy();
        // The wording in force TODAY, only to say — beside a measure recorded
        // under an older one — that the law has since stopped listing it. The
        // record itself is never read through this.
        $today = $this->frameworkFor(Carbon::today());

        return [
            'ulid' => $intervention->ulid,
            'created_batch_ulid' => $intervention->created_batch_ulid,
            // NULLABLE ON PURPOSE. A row whose only name is a label an old
            // process generated has no name, and the screen renders nothing
            // rather than «Legado sem dominio» after a student's name (§1, §3).
            'title' => $intervention->pedagogicalTitle(),
            // Every free-text field goes through the same reading: «x» is a
            // character somebody typed to get past a required field, not an
            // observation about a child (§6).
            'description' => PedagogicalText::meaningful($intervention->description),
            // The four questions. Null is shown as an absence — «sem objetivo
            // registado», never «objetivo geral» (§4).
            'motive_code' => $intervention->motive_code,
            'motive' => PedagogicalText::meaningful($intervention->motive_label),
            'strategy_code' => $intervention->strategy_code,
            'strategy' => PedagogicalText::meaningful($intervention->strategy_label),
            'objective' => PedagogicalText::meaningful($intervention->objective),
            'review_on' => $intervention->review_on?->toDateString(),
            'needs_review' => $intervention->needsReview(),
            // Recuperação / Consolidação / Melhoria (§8). Null on a row
            // recorded before this existed — shown as «não especificada»,
            // never guessed.
            'purpose' => $intervention->purpose?->value,
            'purpose_label' => $intervention->purpose?->label(),
            'frequency' => PedagogicalText::meaningful($intervention->frequency),
            'tracking_indicator' => PedagogicalText::meaningful($intervention->tracking_indicator),
            // Derived from the follow-ups, never stored beside them (§59).
            'effectiveness' => $intervention->currentEffectiveness()?->value,
            'effectiveness_label' => $intervention->currentEffectiveness()?->label(),
            'effectiveness_short' => $intervention->currentEffectiveness()?->shortLabel(),
            'last_followup_on' => $intervention->reviews->first()?->reviewed_on->toDateString(),
            'followup_count' => $intervention->reviews->count(),
            'intervention_type' => $intervention->intervention_type?->value,
            'intervention_type_label' => $intervention->typeLabel(),
            'context' => $intervention->context()?->value,
            'context_label' => $intervention->context()?->label(),
            'target_type' => $intervention->target_type->value,
            'target_label' => $this->targetLabel($intervention),
            // Lets a single-student row link back to their own Evolução page —
            // never resolved for a group or a class-wide intervention, which
            // name no single student to link to.
            'target_enrollment_ulid' => $intervention->target_type === InterventionTargetType::Student
                ? $intervention->participants->first()?->ulid
                : null,
            'participant_ids' => $intervention->participants->pluck('id')->all(),
            'domain_relation' => $intervention->domain_relation->value,
            'domain_id' => $intervention->domain_id,
            'domain' => $intervention->domain?->name,
            // What a compact list should print about domains: a real name, «Todos
            // os domínios», or nothing. «Sem domínio específico» is true and
            // still wrong to print — in a list it sits where a domain name would
            // and reads as one (§5).
            'domain_label' => $intervention->domainLabel(),
            'status' => $intervention->status->value,
            'status_label' => $intervention->status->label(),
            'is_closed' => $intervention->status->isClosed(),
            'creator_name' => $intervention->creator?->name,
            // Null and `manual` read the same (§ InterventionOrigin docblock):
            // both mean a teacher typed this from the form, so the pill below
            // only ever appears for a row an import actually created.
            'origin' => $intervention->origin?->value,
            'origin_label' => $intervention->origin === InterventionOrigin::CharacterisationImport
                ? $intervention->origin->label()
                : null,
            'started_on' => $intervention->started_on->toDateString(),
            'expected_end_on' => $intervention->expected_end_on?->toDateString(),
            // A cue, never a state change: the measure stays open until the
            // teacher decides otherwise.
            'validity_ended' => $intervention->validityEnded(),
            'concluded_on' => $intervention->concluded_on?->toDateString(),
            'available_for_reports' => $intervention->available_for_reports,
            // Readable, not just written: a record can now say which version of
            // the law framed it, which is what makes a resolution that drifts
            // from the stamp visible instead of silent.
            'legal_framework_code' => $intervention->legal_framework_code,
            // «DL 54/2018, na redação de …»: which text the record's framing
            // refers to, shown discreetly beside it. Null when there is no
            // framing to refer, or no framework to name.
            'legal_framework_wording' => $taxonomy && ($intervention->hasConfirmedLegalFraming() || $intervention->supportMeasures->isNotEmpty())
                ? $framework->wording()
                : null,
            'legal_framing' => $intervention->hasConfirmedLegalFraming() ? [
                'level' => $intervention->support_measure_level?->value,
                'level_label' => $intervention->support_measure_level?->label(),
                'measure' => $intervention->support_measure_code?->value,
                'measure_label' => $intervention->support_measure_code === null
                    ? null
                    : $framework->measureLabel($intervention->support_measure_code),
                'evaluation_adaptation' => $intervention->evaluation_adaptation_code?->value,
                'evaluation_adaptation_label' => $intervention->evaluation_adaptation_code?->label(),
                'source' => $intervention->legal_mapping_source?->value,
                'source_label' => $intervention->legal_mapping_source?->label(),
            ] : null,
            'support_measures' => $intervention->supportMeasures->map(function (InterventionSupportMeasure $measure) use ($framework, $today) {
                $reference = $framework->legalReferenceFor($measure->support_measure_code);
                $current = $today->code() === $framework->code() ? null : $today->legalReferenceFor($measure->support_measure_code);

                return [
                    'ulid' => $measure->ulid,
                    'level' => $measure->support_measure_level->value,
                    'level_label' => $measure->support_measure_level->label(),
                    'code' => $measure->support_measure_code->value,
                    'code_label' => $framework->measureLabel($measure->support_measure_code),
                    'source' => $measure->legal_mapping_source?->value,
                    // Where the diploma names it, in the wording that framed
                    // it — null when that wording does not name it at all.
                    'citation' => $reference?->citation(),
                    // «Revogada» / «Deixou de ser uma medida» NO REGIME ATUAL —
                    // said beside the measure as it was recorded, which is
                    // never hidden or rewritten because the law moved on.
                    'current_status_label' => $current !== null && ! $current->status->isSelectable()
                        ? $current->status->label()
                        : null,
                ];
            })->all(),
            // Newest first, which is how the model orders them. The detail
            // screen reverses it to read the story forwards (§29).
            'reviews' => $intervention->reviews->map(fn (InterventionReview $review) => [
                'ulid' => $review->ulid,
                'reviewed_on' => $review->reviewed_on->toDateString(),
                'effectiveness' => $review->effectiveness?->value,
                'effectiveness_label' => $review->effectiveness?->label(),
                // Valor anterior à decisão como campo próprio: lê-se como foi
                // escrito, com a marca de que é um registo antigo.
                'effectiveness_legacy' => $review->effectiveness?->isLegacy() === true,
                'implementation' => $review->implementation?->value,
                'implementation_label' => $review->implementation?->label(),
                'adequacy' => $review->adequacy?->value,
                'adequacy_label' => $review->adequacy?->label(),
                'decision' => $review->decision?->value,
                'decision_label' => $review->decision?->label(),
                'notes' => $review->notes,
            ])->all(),
        ];
    }

    /**
     * Who the intervention was for, in one line: the student's name, the number
     * of students in the group, or simply the class.
     */
    protected function targetLabel(Intervention $intervention): string
    {
        return match ($intervention->target_type) {
            InterventionTargetType::SchoolClass => __('Turma inteira'),
            InterventionTargetType::Student => $intervention->participants
                ->map(fn (Enrollment $enrollment) => optional($enrollment->student->identity)->display_name ?? __('(sem identidade)'))
                ->first() ?? __('(sem aluno)'),
            InterventionTargetType::Group => __(':count alunos', ['count' => $intervention->participants->count()]),
        };
    }

    protected function user(): User
    {
        /** @var User $user */
        $user = request()->user();

        return $user;
    }
}
