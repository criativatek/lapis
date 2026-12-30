<?php

namespace App\Http\Controllers;

use App\Actions\Interventions\BulkChangeInterventionStatus;
use App\Actions\Interventions\ChangeInterventionStatus;
use App\Actions\Interventions\CreateIntervention;
use App\Http\Controllers\Concerns\HandlesInterventionPayload;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Http\Requests\StoreInterventionRequest;
use App\Http\Requests\UpdateInterventionRequest;
use App\Models\AcademicPeriod;
use App\Models\CatalogueFamily;
use App\Models\Domain;
use App\Models\Enrollment;
use App\Models\Intervention;
use App\Models\InterventionAdequacy;
use App\Models\InterventionContext;
use App\Models\InterventionDecision;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionEffectiveness;
use App\Models\InterventionImplementation;
use App\Models\InterventionPurpose;
use App\Models\InterventionReadingAnchor;
use App\Models\InterventionReview;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\ReadingAnchorCriterion;
use App\Models\SchoolClass;
use App\Models\SupportMeasureCode;
use App\Models\SupportMeasureLevel;
use App\Models\User;
use App\Services\Accompaniment\MeasureCollaboration;
use App\Services\Accompaniment\MeasureGoalLinks;
use App\Services\Audit\AuditLog;
use App\Services\Interventions\AnchoredMeasuresForClass;
use App\Services\Interventions\AssessmentAdaptations;
use App\Services\Interventions\BuildReadingAnchor;
use App\Services\Interventions\BuiltReadingAnchor;
use App\Services\Interventions\MeasureDomainComparison;
use App\Services\Interventions\ReadingAnchorPresenter;
use App\Services\Reporting\ReportLibraryProvider;
use App\Support\Entitlements\Entitlements;
use App\Support\Interventions\CataloguePick;
use App\Support\Interventions\InterventionAuditProperties;
use App\Support\Interventions\InterventionLegalFramework;
use App\Support\Interventions\LegalFrameworkResolver;
use App\Support\Interventions\LegalFrameworkVersionPayload;
use App\Support\Interventions\MeasureCatalogue;
use App\Support\Tenancy\CurrentOrganization;
use App\Support\Usage\UsageEventType;
use App\Support\Usage\UsageRecorder;
use App\Support\Usage\UsageSnapshots;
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
 *
 * Numa sessão de suporte técnico (`impersonator_id` na sessão) todas as escritas
 * — registar, editar, mudar o estado, rever, remover — recusam com 403
 * (RefusesDuringImpersonation). Ler continua permitido.
 */
class InterventionController extends Controller
{
    use HandlesInterventionPayload;
    use RefusesDuringImpersonation;

    /** A point key as the Análise writes it: `period:<ulid>` or `moment:<ulid>`. */
    private const READING_POINT = '/^(period|moment):[0-9a-z]{26}$/';

    public function __construct(
        protected LegalFrameworkResolver $frameworks,
        protected ReportLibraryProvider $library,
        protected AuditLog $audit,
        protected CreateIntervention $creator,
        protected BuildReadingAnchor $readingAnchors,
    ) {}

    public function index(): Response
    {
        $classes = SchoolClass::query()->inSchool()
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

    public function show(Request $request, SchoolClass $class, BulkChangeInterventionStatus $bulkPreview, AnchoredMeasuresForClass $anchoredMeasures, AssessmentAdaptations $adaptations, MeasureCollaboration $collaborations, MeasureGoalLinks $goals, ReadingAnchorPresenter $readingAnchorPresenter): Response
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
            ->with(['participants.student.identity', 'domain', 'reviews', 'creator', 'supportMeasures', 'readingAnchor.assessmentMoment', 'readingAnchor.domain'])
            ->orderByDesc('started_on')
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        // «Pedir colaboração» a partir de uma medida da turma e o estado dos pedidos de quem vê
        // (0.262.0; MeasureCollaboration) — por ulid da medida.
        $collaboration = $collaborations->forMeasures($interventions, $this->user(), $class);
        // Os objetivos que cada medida serve, só os que quem vê já podia ler (MeasureGoalLinks).
        $goalsByMeasure = $goals->forMeasures($interventions, $this->user());
        // A observação que fundamentou cada medida, quando a houve (E17, P2): os valores só para quem lê resultados.
        $readingAnchorsByMeasure = $readingAnchorPresenter->forMeasures($interventions, $class);
        // «Antes e depois» (E17, P3): só numa medida com leitura guardada e para quem a pode comparar.
        $compares = app(MeasureDomainComparison::class)->isAvailable();
        $interventions = $interventions->map(fn (Intervention $intervention): array => [
            ...$this->presentIntervention($intervention),
            'goals' => $goalsByMeasure[$intervention->ulid] ?? [],
            'reading_anchor' => $readingAnchorsByMeasure[$intervention->ulid] ?? null,
            'comparison_href' => $compares && $intervention->readingAnchor !== null
                ? route('interventions.comparison', $intervention->ulid)
                : null,
            // O que se mostra ao lado de uma revisão (E17, P5), pedido quando se abre.
            'review_context_href' => route('interventions.review-context', $intervention->ulid),
            // «Desde o início desta medida» (§10.1), pedida quando se abre: numa adaptação aberta
            // que nomeia alunos. Os resultados são os que quem leciona a turma já lê.
            'since_start_href' => $intervention->status->isOpen()
                && $intervention->target_type !== InterventionTargetType::SchoolClass
                && $adaptations->isAdaptation($intervention)
                    ? route('interventions.since-start', $intervention->ulid)
                    : null,
        ]);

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
            'catalogueEntries' => MeasureCatalogue::entries($framework),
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
            'measureCollaboration' => (object) $collaboration,
            // Os objetivos dos alunos da turma que uma medida pode servir (EE06).
            'goalOptions' => $goals->optionsForClass($class, $this->user()),
            // «Medidas do acompanhamento do aluno» (E13, incremento F): as medidas
            // ancoradas no aluno que se aplicam a esta turma, SÓ LEITURA e só o que
            // serve à turma (StudentReadingTable::ANCHORED_MEASURES). Uma medida, muitos
            // leitores: nunca copiadas para a turma. Fora dos filtros e do lote.
            'accompanimentMeasures' => $anchoredMeasures->rows($class, $this->user()),
            // O mapa de adaptações ao processo de avaliação da turma — as das medidas da
            // turma e as do acompanhamento que se aplicam a ela, pela fonte única do aviso.
            'assessmentAdaptationsMap' => $adaptations->forClass($class)['students'],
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
        $reading = $this->readingFrom($request, $class);
        $enrollments = $this->prefillEnrollments($request, $class);

        if ($enrollments === [] && $reading === null) {
            return null;
        }

        $domainId = filter_var($request->query('dominio'), FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
        $domain = $domainId === null
            ? null
            : Domain::query()
                ->where('subject_id', $class->subject_id)
                ->whereKey($domainId)
                ->first();

        // O domínio da leitura é o domínio visado, quando o pedido não nomeou outro.
        $domain ??= $reading === null || $reading['domain_ulid'] === null
            ? null
            : Domain::query()->where('subject_id', $class->subject_id)->where('ulid', $reading['domain_ulid'])->first();

        return [
            'target_type' => match (true) {
                count($enrollments) === 1 => InterventionTargetType::Student->value,
                count($enrollments) >= 2 => InterventionTargetType::Group->value,
                default => InterventionTargetType::SchoolClass->value,
            },
            'enrollment_ids' => array_map(fn (Enrollment $enrollment): int => $enrollment->id, $enrollments),
            'name' => count($enrollments) === 1 ? optional($enrollments[0]->student->identity)->display_name : null,
            'domain_relation' => $domain === null
                ? InterventionDomainRelation::None->value
                : InterventionDomainRelation::Specific->value,
            'domain_id' => $domain?->getKey(),
            // Uma estratégia pedagógica corrente não é uma medida formal: quem chega de uma leitura
            // de resultados abre o formulário SEM enquadramento legal (E17, P1). O professor pode
            // escolher outro caminho antes de gravar.
            'legal_framing' => $reading === null ? null : 'none',
            // A chave do que se leu, só: o servidor relê tudo ao gravar (BuildReadingAnchor).
            'reading_anchor' => $reading === null ? null : [
                'leitura' => $reading['leitura'],
                'criterio' => $reading['criterio'],
                'dominio' => $reading['domain_ulid'],
            ],
            // As palavras com que o formulário diz de que leitura nasce. Só para mostrar: não voltam
            // no pedido de criação.
            'reading_summary' => $reading === null ? null : $this->readingAnchors->summarise($class, $reading),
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
     * Quem abre o formulário: um aluno (`aluno`) ou vários (`alunos[]`, uma medida de grupo), sempre
     * inscrições ATIVAS desta turma — o que não for, ignora-se em silêncio, como o resto do prefill.
     *
     * @return list<Enrollment>
     */
    protected function prefillEnrollments(Request $request, SchoolClass $class): array
    {
        $ulids = [];

        $single = $request->query('aluno');
        if (is_string($single) && $single !== '') {
            $ulids[] = $single;
        }

        $many = $request->query('alunos');
        if (is_array($many)) {
            foreach (array_slice($many, 0, 200) as $ulid) {
                if (is_string($ulid) && $ulid !== '') {
                    $ulids[] = $ulid;
                }
            }
        }

        if ($ulids === []) {
            return [];
        }

        return array_values($class->activeEnrollments()->with('student.identity')->whereIn('ulid', array_unique($ulids))->inClassOrder()->get()->all());
    }

    /**
     * A leitura de resultados de que a medida pode nascer (E17, P1/P2): o ponto da Análise, o
     * critério com que se escolheram os alunos e o domínio. Só a FORMA se confere aqui — o que ela
     * diz relê-se no servidor ao gravar — e só para quem pode ler a Análise (a mesma regra da
     * página): sem ela, o formulário abre como sempre abriu.
     *
     * @return array{leitura: string, criterio: string, domain_ulid: string|null}|null
     */
    protected function readingFrom(Request $request, SchoolClass $class): ?array
    {
        $point = $request->query('leitura');
        $criterion = ReadingAnchorCriterion::tryFrom((string) $request->query('criterio'));
        $domain = $request->query('dominio_leitura');

        if (! is_string($point) || preg_match(self::READING_POINT, $point) !== 1 || $criterion === null) {
            return null;
        }

        if (! app(Entitlements::class)->allows(BuildReadingAnchor::ANALYTICS_MODULE)) {
            return null;
        }

        return [
            'leitura' => $point,
            'criterio' => $criterion->value,
            'domain_ulid' => is_string($domain) && preg_match('/^[0-9a-z]{26}$/', $domain) === 1 ? $domain : null,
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
        $this->refuseDuringImpersonation($request);
        Gate::authorize('update', $class);

        $validated = $this->validatePayload($request, isCreate: true);
        /** @var list<string> $typeValues */
        $typeValues = $validated['intervention_types'];
        $picks = array_map(CataloguePick::from(...), $typeValues);
        $this->guardCrossReferences($class, $validated, isNew: true);

        // A leitura de resultados de que a medida nasce (E17, P2): facultativa, relida no servidor
        // e nunca a razão de a medida falhar. Fora da transação, que é só de escrita.
        $anchor = $this->readingAnchorFor($request, $class, $validated);

        // Resolved at the intervention's own date, not today's.
        $framework = $this->frameworkFor(Carbon::parse($validated['started_on']));
        $reasoning = $this->resolveReasoning($validated);
        $batchUlid = count($picks) > 1 ? (string) Str::ulid() : null;

        /** @var array<string, array{added: int, removed: int}> $goalChanges */
        $goalChanges = [];

        $interventions = DB::transaction(function () use ($class, $validated, $picks, $framework, $reasoning, $batchUlid, $anchor, &$goalChanges): array {
            $participantIds = $validated['enrollment_ids'] ?? [];
            $created = [];

            foreach ($picks as $pick) {
                $type = $pick->type;
                [$framing, $measuresPayload] = $this->resolveEntryFraming($framework, $pick, $validated);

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
                        'title' => $reasoning['strategy_label'] ?? $pick->label($framework),
                        // The designation stamped at write time. `title` cannot
                        // serve as this snapshot: it holds the strategy's label
                        // whenever the teacher picked one from the library.
                        // For an entry, the measure's or adaptation's own name.
                        'intervention_type_label' => $pick->label($framework),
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

                $this->syncSupportMeasures($intervention, $measuresPayload, $framing);
                $goalChanges[$intervention->ulid] = $this->syncCurricularAdaptation($intervention, $validated, $this->user());

                if ($anchor?->attributes !== null) {
                    InterventionReadingAnchor::create([
                        ...$anchor->attributes,
                        'intervention_id' => $intervention->getKey(),
                        'created_by' => $this->user()->getKey(),
                        'created_at' => now(),
                    ]);
                }

                $created[] = $intervention;
            }

            return $created;
        });

        foreach ($interventions as $intervention) {
            $this->record('intervention.created', $intervention, [
                'created_batch_ulid' => $batchUlid,
                ...$this->goalAudit($goalChanges[$intervention->ulid]),
                ...InterventionAuditProperties::readingAnchor($intervention->readingAnchor),
            ]);
        }

        // Uma ação com N medidas criadas (um pedido com vários tipos), nunca N.
        $usage->action(
            UsageEventType::InterventionCreated,
            $batchUlid !== null ? 'batch:'.$batchUlid : $interventions[0],
            count($interventions),
        );

        $registered = count($interventions) === 1
            ? __('Intervenção registada.')
            : __(':count medidas pedagógicas registadas.', ['count' => count($interventions)]);

        // Pedida a leitura e não reproduzida: a medida existe e o aviso di-lo, sem valores nem nomes.
        Inertia::flash('toast', $anchor !== null && ! $anchor->isBuilt()
            ? ['type' => 'warning', 'message' => $registered.' '.$anchor->notice]
            : ['type' => 'success', 'message' => $registered]);

        return back();
    }

    /**
     * A âncora de leitura pedida com a medida, se a houver (E17, P2). Do cliente só vêm três chaves
     * (o ponto lido, o critério e o domínio); os alunos são os da própria medida, já validados.
     *
     * @param  array<string, mixed>  $validated
     */
    protected function readingAnchorFor(Request $request, SchoolClass $class, array $validated): ?BuiltReadingAnchor
    {
        $asked = $request->validate([
            'reading_anchor' => ['nullable', 'array'],
            'reading_anchor.leitura' => ['required_with:reading_anchor', 'string', 'regex:'.self::READING_POINT],
            'reading_anchor.criterio' => ['required_with:reading_anchor', Rule::enum(ReadingAnchorCriterion::class)],
            'reading_anchor.dominio' => ['nullable', 'string', 'regex:/^[0-9a-z]{26}$/'],
        ])['reading_anchor'] ?? null;

        if (! is_array($asked) || ! isset($asked['leitura'], $asked['criterio'])) {
            return null;
        }

        /** @var list<int> $participantIds */
        $participantIds = array_values(array_unique($validated['enrollment_ids'] ?? []));
        $participants = $validated['target_type'] === InterventionTargetType::SchoolClass->value
            ? $class->activeEnrollments()->get()
            : $class->activeEnrollments()->whereKey($participantIds)->get();

        return $this->readingAnchors->build($class, $this->user(), array_values($participants->all()), [
            'leitura' => (string) $asked['leitura'],
            'criterio' => (string) $asked['criterio'],
            'dominio' => isset($asked['dominio']) ? (string) $asked['dominio'] : null,
        ]);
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
            // Sem o título: é texto livre do professor, cifrado na base de dados, e o diário de
            // auditoria não pode ser o sítio onde ele continua em claro.
            summary: __('Intervenção — :class', [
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
        $this->refuseDuringImpersonation($request);
        $class = $this->classOf($intervention);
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

        $goals = DB::transaction(function () use ($intervention, $validated, $type, $framing, $reasoning, $typeChanged, $labelWasTypeDerived, $previousLabel): array {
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

            return $this->syncCurricularAdaptation($intervention, $validated, $this->user());
        });

        $this->record('intervention.updated', $intervention->refresh(), $this->goalAudit($goals));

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
        $this->refuseDuringImpersonation($request);
        Gate::authorize('update', $this->classOf($intervention));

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
        $this->refuseDuringImpersonation($request);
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
        $this->refuseDuringImpersonation($request);
        Gate::authorize('update', $this->classOf($intervention));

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

    public function destroy(Request $request, Intervention $intervention): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        Gate::authorize('update', $this->classOf($intervention));

        $intervention->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Intervenção removida.')]);

        return back();
    }

    public function destroyBatch(Request $request, Intervention $intervention): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        Gate::authorize('update', $this->classOf($intervention));

        if ($intervention->created_batch_ulid === null) {
            throw ValidationException::withMessages(['batch' => __('Este registo não pertence a um lote.')]);
        }

        DB::transaction(function () use ($intervention): void {
            $batch = Intervention::query()
                ->where('created_batch_ulid', $intervention->created_batch_ulid)
                ->lockForUpdate()
                ->get();

            foreach ($batch as $batchIntervention) {
                Gate::authorize('update', $this->classOf($batchIntervention));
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
     * A turma de uma medida DA TURMA. Uma medida ancorada no aluno (num
     * acompanhamento, sem turma) não existe nestas rotas: responde 404, como um
     * registo que não existe — escreve-se só pelas rotas do acompanhamento
     * (AccompanimentStudentMeasureController), com a sua própria regra de acesso.
     */
    protected function classOf(Intervention $intervention): SchoolClass
    {
        $class = $intervention->schoolClass;

        abort_if($intervention->isStudentAnchored() || ! $class instanceof SchoolClass, 404);

        return $class;
    }

    protected function user(): User
    {
        /** @var User $user */
        $user = request()->user();

        return $user;
    }
}
