<?php

namespace App\Http\Controllers;

use App\Actions\Interventions\ChangeInterventionStatus;
use App\Http\Controllers\Concerns\HandlesInterventionPayload;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\Accompaniment;
use App\Models\CatalogueFamily;
use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\Intervention;
use App\Models\InterventionAdequacy;
use App\Models\InterventionContext;
use App\Models\InterventionDecision;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionEffectiveness;
use App\Models\InterventionImplementation;
use App\Models\InterventionPurpose;
use App\Models\InterventionReview;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Rules\BelongsToCurrentOrganization;
use App\Services\Accompaniment\MeasureCollaboration;
use App\Services\Accompaniment\MeasureGoalLinks;
use App\Services\Audit\AuditLog;
use App\Services\Interventions\AssessmentAdaptations;
use App\Services\Reporting\ReportLibraryProvider;
use App\Support\Accompaniment\StudentMeasureAccess;
use App\Support\Interventions\CataloguePick;
use App\Support\Interventions\InterventionAuditProperties;
use App\Support\Interventions\InterventionLegalFramework;
use App\Support\Interventions\LegalFrameworkResolver;
use App\Support\Interventions\LegalFrameworkVersionPayload;
use App\Support\Interventions\MeasureCatalogue;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * MEDIDAS INDEPENDENTES DA TURMA (E13, incremento F; docs/domain-model.md §10.14).
 *
 * Uma medida, estratégia ou adaptação ligada DIRETAMENTE a um aluno, no contexto de
 * um acompanhamento. Não é um segundo sistema de medidas: é a mesma `Intervention`,
 * com a outra âncora (aluno + acompanhamento, sem turma), escrita pelo mesmo
 * formulário (`interventions/Show`, em modo «acompanhamento») e validada,
 * enquadrada e apresentada pelo mesmo código (HandlesInterventionPayload).
 *
 * QUEM: quem tem hoje um acompanhamento vigente do aluno (StudentPolicy::manageMeasures,
 * StudentMeasureAccess). A todos os outros — o responsável da instituição, os
 * professores das turmas, outra organização, um ulid forjado — responde 404, nunca
 * 403. Os professores das turmas leem a parte que lhes serve pela turma.
 *
 * NUNCA AUTOMÁTICO: terminar o acompanhamento deixa as medidas como história; só
 * «Continuar esta medida» as volta a ancorar, num gesto expresso.
 *
 * SEM TEXTO FORA DA MEDIDA: a auditoria leva ids e decisões, nunca o motivo, a
 * descrição, o contexto, as notas, nem o nome do aluno; nada vai para emails,
 * notificações, pesquisa, títulos de página nem IA. Nunca disponível para
 * relatórios (`available_for_reports` sempre falso).
 *
 * SESSÃO DE SUPORTE: numa sessão de suporte técnico as escritas (registar, alterar, mudar o
 * estado, rever, continuar, remover) recusam com 403 (RefusesDuringImpersonation).
 */
class AccompanimentStudentMeasureController extends Controller
{
    use HandlesInterventionPayload;
    use RefusesDuringImpersonation;

    /** Quantas medidas a página lista no máximo, como «Estratégias e Medidas». */
    private const MAX_ROWS = 200;

    /**
     * `?voltar=medidas`: o formulário foi aberto a partir do separador «Medidas e adaptações»
     * («Registar medida») e é para lá que se volta — pela ligação «Voltar» e depois de
     * registar. Um valor fixo, nunca um endereço: não há redirecionamento para onde o pedido
     * mandar. Não muda quem pode: a porta continua a ser StudentPolicy::manageMeasures.
     */
    public const RETURN_TO_TAB = 'medidas';

    public function __construct(
        protected LegalFrameworkResolver $frameworks,
        protected ReportLibraryProvider $library,
        protected AuditLog $audit,
        protected StudentMeasureAccess $measureAccess,
        protected CurrentOrganization $currentOrganization,
    ) {}

    public function index(Request $request, Student $student, MeasureGoalLinks $goals): Response
    {
        Gate::authorize('manageMeasures', $student);

        $user = $this->user();
        $student->loadMissing('identity');
        $framework = $this->frameworkFor(Carbon::now());
        $fromTab = $this->cameFromTheMeasuresTab($request);

        $measures = Intervention::query()
            ->studentAnchored()
            ->where('student_id', $student->getKey())
            ->with(['participants', 'reviews', 'creator', 'supportMeasures', 'subjects:id,name', 'responsibles:id,name', 'accompaniment.professional:id,name'])
            ->orderByDesc('started_on')
            ->orderByDesc('id')
            ->limit(self::MAX_ROWS)
            ->get();
        $goalsByMeasure = $goals->forMeasures($measures, $user);

        return Inertia::render('interventions/Show', [
            'schoolClass' => null,
            'anchor' => [
                'kind' => 'accompaniment',
                'student' => ['ulid' => $student->ulid, 'identification' => $student->identificationLabel()],
                'endpoints' => [
                    'store' => route('accompaniment.students.measures.store', $fromTab ? [$student->ulid, 'voltar' => self::RETURN_TO_TAB] : [$student->ulid]),
                    'measure' => url('acompanhamento/medidas'),
                ],
                'subjects' => Subject::query()->forSchool()->orderBy('name')->get(['id', 'name'])
                    ->map(fn (Subject $subject): array => ['id' => (int) $subject->getKey(), 'name' => $subject->name])->values()->all(),
                'professionals' => $this->eligibleResponsibles($student)
                    ->reject(fn (User $professional): bool => (int) $professional->getKey() === (int) $user->getKey())
                    ->map(fn (User $professional): array => ['id' => (int) $professional->getKey(), 'name' => $professional->name])
                    ->values()->all(),
            ],
            'enrollments' => [],
            'activeEnrollmentIds' => [],
            'domains' => [],
            'periods' => [],
            'types' => InterventionType::catalogue($framework),
            'catalogueEntries' => MeasureCatalogue::entries($framework),
            'contexts' => array_map(
                fn (InterventionContext $context) => ['value' => $context->value, 'label' => $context->label()],
                InterventionContext::cases(),
            ),
            'domainRelations' => [],
            'targetTypes' => [],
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
            'legalFrameworkVersions' => array_map(
                fn (InterventionLegalFramework $version) => LegalFrameworkVersionPayload::for($version, withTypes: true),
                $this->frameworks->versionsFor($this->currentOrganization->get()),
            ),
            'effectivenessOptions' => InterventionEffectiveness::options(),
            'implementationOptions' => InterventionImplementation::options(),
            'adequacyOptions' => InterventionAdequacy::options(),
            'decisionOptions' => InterventionDecision::options(),
            'statusOptions' => InterventionStatus::options(),
            'purposeOptions' => InterventionPurpose::options(),
            'library' => [
                'difficulties' => $this->library->difficulties(),
                'strategies' => $this->library->strategiesByDifficulty(),
            ],
            'filters' => [],
            'interventions' => $measures->map(fn (Intervention $intervention): array => $this->presentAnchored($intervention, $student, $user) + ['goals' => $goalsByMeasure[$intervention->ulid] ?? []])->values()->all(),
            // Os objetivos do aluno que uma medida pode servir (EE06).
            'goalOptions' => $goals->optionsForStudent($student, $user),
            'bulkStatus' => [],
            'prefill' => null,
            // O estado dos pedidos que quem lê fez a partir de cada medida — internos e diretos.
            'measureCollaboration' => (object) app(MeasureCollaboration::class)->forMeasures($measures, $user),
            'backTo' => $fromTab ? [
                'label' => __('Voltar a Medidas e adaptações'),
                'href' => route('accompaniment.measures'),
            ] : [
                'label' => __('Voltar ao aluno'),
                'href' => route('accompaniment.students.show', $student->ulid),
            ],
        ]);
    }

    private function cameFromTheMeasuresTab(Request $request): bool
    {
        return $request->query('voltar') === self::RETURN_TO_TAB;
    }

    public function store(Request $request, Student $student): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        Gate::authorize('manageMeasures', $student);

        $user = $this->user();
        $anchor = $this->measureAccess->anchorFor($user, $student);
        abort_if($anchor === null, 404);

        $this->normaliseAnchoredRequest($request);
        $validated = $this->validatePayload($request, isCreate: true);
        $extras = $this->validateAnchoredExtras($request, $student, null);

        /** @var list<string> $typeValues */
        $typeValues = $validated['intervention_types'];
        $picks = array_map(CataloguePick::from(...), $typeValues);
        $framework = $this->frameworkFor(Carbon::parse($validated['started_on']));
        $reasoning = $this->resolveReasoning($validated);

        $created = DB::transaction(function () use ($picks, $framework, $validated, $reasoning, $extras, $student, $anchor, $user): array {
            $created = [];

            foreach ($picks as $pick) {
                $type = $pick->type;
                [$framing, $measuresPayload] = $this->resolveEntryFraming($framework, $pick, $validated);

                $intervention = new Intervention;
                $intervention->forceFill([
                    ...$this->anchoredAttributes($validated, $reasoning, $type, $extras),
                    ...($pick->isEntry() && ($reasoning['strategy_label'] ?? null) === null ? ['title' => $pick->label($framework)] : []),
                    'intervention_type_label' => $pick->label($framework),
                    'description_source' => InterventionDescriptionSource::Manual,
                    'status' => InterventionStatus::New,
                    ...$framing,
                    // A ÂNCORA: o aluno e o acompanhamento vigente de quem cria.
                    'class_id' => null,
                    'student_id' => $student->getKey(),
                    'accompaniment_id' => $anchor->getKey(),
                    'created_by' => $user->getKey(),
                ])->save();

                $this->syncSupportMeasures($intervention, $measuresPayload, $framing);
                $this->syncAnchoredLists($intervention, $extras);
                $goals = $this->syncCurricularAdaptation($intervention, $validated, $user);
                $created[] = [$intervention, $this->goalAudit($goals)];
            }

            return $created;
        });

        foreach ($created as [$intervention, $properties]) {
            $this->recordAnchored('intervention.created', $intervention, $user, $properties);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => count($created) === 1
            ? __('Medida registada.')
            : __(':count medidas registadas.', ['count' => count($created)])]);

        // Registada a partir do separador «Medidas e adaptações»: volta-se a ele, onde a
        // medida nova já aparece no grupo do aluno.
        return $this->cameFromTheMeasuresTab($request)
            ? redirect()->route('accompaniment.measures')
            : back();
    }

    public function update(Request $request, Intervention $intervention): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        $user = $this->user();
        $this->authorizeWrite($user, $intervention);

        $this->normaliseAnchoredRequest($request);
        $validated = $this->validatePayload($request, existing: $intervention);
        /** @var Student $student */
        $student = $intervention->student;
        $extras = $this->validateAnchoredExtras($request, $student, $intervention);
        $type = InterventionType::from($validated['intervention_type']);

        // A data de início submetida, nunca a de hoje: a medida lê-se pela lei em vigor
        // quando começou, e uma edição não a muda de regime sem o dizer.
        $framework = $this->frameworkFor(Carbon::parse($validated['started_on']));
        $this->guardFrameworkBoundary($intervention, $framework, $validated);
        $this->guardLegalFramingConflict($framework, $intervention, $type, $validated);
        $framing = $this->resolveLegalFraming($framework, $type, $validated, $intervention);
        $reasoning = $this->resolveReasoning($validated);

        $previousType = $intervention->intervention_type;
        $previousLabel = $intervention->intervention_type_label;
        $labelWasTypeDerived = $previousType !== null && $previousLabel === $previousType->label();

        $goals = DB::transaction(function () use ($intervention, $validated, $reasoning, $type, $extras, $framing, $previousType, $previousLabel, $labelWasTypeDerived, $user): array {
            $intervention->forceFill([
                ...$this->anchoredAttributes($validated, $reasoning, $type, $extras),
                'intervention_type_label' => ($previousType !== $type || $labelWasTypeDerived) ? $type->label() : $previousLabel,
                ...$framing,
            ])->save();

            $this->syncSupportMeasures($intervention, $validated, $framing);
            $this->syncAnchoredLists($intervention, $extras);

            return $this->syncCurricularAdaptation($intervention, $validated, $user);
        });

        $this->recordAnchored('intervention.updated', $intervention->refresh(), $user, $this->goalAudit($goals));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Medida atualizada.')]);

        return back();
    }

    public function updateStatus(Request $request, Intervention $intervention, ChangeInterventionStatus $changer): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        $user = $this->user();
        $this->authorizeWrite($user, $intervention);

        $validated = $request->validate([
            'status' => ['required', Rule::enum(InterventionStatus::class)],
            'effectiveness' => ['nullable', Rule::enum(InterventionEffectiveness::class)->only(InterventionEffectiveness::selectable())],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $status = InterventionStatus::from($validated['status']);
        $was = $intervention->status;

        DB::transaction(fn () => $changer->transition($intervention, $status, $user, $validated['effectiveness'] ?? null, $validated['notes'] ?? null));
        $changer->audit($intervention, $was, $status, $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Estado atualizado.')]);

        return back();
    }

    /**
     * A revisão da medida (D11): a mesma de uma medida da turma — observação,
     * implementação, adequação e decisão, todas opcionais; uma decisão que não seja
     * «manter» tem de ser fundamentada. Nenhuma muda o estado sozinha.
     */
    public function addReview(Request $request, Intervention $intervention): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        $user = $this->user();
        $this->authorizeWrite($user, $intervention);

        $validated = $request->validate([
            'reviewed_on' => ['required', 'date'],
            'effectiveness' => ['nullable', Rule::enum(InterventionEffectiveness::class)->only(InterventionEffectiveness::selectable())],
            'implementation' => ['nullable', Rule::enum(InterventionImplementation::class)],
            'adequacy' => ['nullable', Rule::enum(InterventionAdequacy::class)],
            'decision' => ['nullable', Rule::enum(InterventionDecision::class)],
            'notes' => ['nullable', 'string', 'max:2000'],
            'review_on' => ['nullable', 'date'],
            'clear_review' => ['sometimes', 'boolean'],
        ]);

        $decision = isset($validated['decision']) ? InterventionDecision::from($validated['decision']) : null;

        if ($decision?->requiresGrounds() === true && trim((string) ($validated['notes'] ?? '')) === '') {
            throw ValidationException::withMessages([
                'notes' => __('Escreva o fundamento da decisão «:decision».', ['decision' => mb_strtolower($decision->label())]),
            ]);
        }

        DB::transaction(function () use ($intervention, $validated, $user): InterventionReview {
            $review = $intervention->reviews()->create([
                'reviewed_on' => $validated['reviewed_on'],
                'effectiveness' => $validated['effectiveness'] ?? null,
                'implementation' => $validated['implementation'] ?? null,
                'adequacy' => $validated['adequacy'] ?? null,
                'decision' => $validated['decision'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'reviewed_by' => $user->getKey(),
            ]);

            if (($validated['clear_review'] ?? false) === true) {
                $intervention->forceFill(['review_on' => null])->save();
            } elseif (($validated['review_on'] ?? null) !== null) {
                $intervention->forceFill(['review_on' => $validated['review_on']])->save();
            }

            return $review;
        });

        // As decisões viajam; a nota é texto sobre uma criança e não viaja.
        $this->recordAnchored('intervention.followup_added', $intervention->refresh(), $user, [
            'reviewed_on' => $validated['reviewed_on'],
            'effectiveness' => $validated['effectiveness'] ?? null,
            'implementation' => $validated['implementation'] ?? null,
            'adequacy' => $validated['adequacy'] ?? null,
            'decision' => $validated['decision'] ?? null,
            'has_note' => ($validated['notes'] ?? null) !== null,
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Acompanhamento registado.')]);

        return back();
    }

    public function destroy(Request $request, Intervention $intervention): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        $user = $this->user();
        $this->authorizeWrite($user, $intervention);

        $this->recordAnchored('intervention.deleted', $intervention, $user);
        $intervention->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Medida removida.')]);

        return back();
    }

    /**
     * «CONTINUAR ESTA MEDIDA» — a única forma de uma medida da história de um
     * acompanhamento terminado voltar a ser aplicada, e sempre por um gesto expresso
     * de quem acompanha HOJE o aluno. Nunca há renovação automática.
     *
     * A regra mais simples que não duplica: a MESMA medida volta a ancorar-se no
     * acompanhamento vigente de quem a continua. Nada se copia: autoria
     * (`created_by`), datas, enquadramento legal (estampa e nível, pela data de
     * início, que não muda) e revisões ficam como estavam; o acompanhamento anterior
     * fica na auditoria (`from_accompaniment_id`).
     */
    public function continue(Request $request, Intervention $intervention): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        $user = $this->user();
        abort_unless($intervention->isStudentAnchored() && $this->measureAccess->mayContinue($user, $intervention), 404);

        /** @var Student $student */
        $student = $intervention->student;
        $anchor = $this->measureAccess->anchorFor($user, $student);
        abort_if($anchor === null, 404);

        $from = (int) $intervention->accompaniment_id;
        $intervention->forceFill(['accompaniment_id' => $anchor->getKey()])->save();

        $this->recordAnchored('intervention.continued', $intervention->refresh(), $user, [
            'from_accompaniment_id' => $from,
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('A medida continua neste acompanhamento.')]);

        return back();
    }

    /**
     * Uma medida ancorada no aluno é sempre de UM aluno, sem inscrição, sem
     * domínio de disciplina: o pedido diz-se aqui, para o validador partilhado (o
     * das medidas da turma) não ter de saber que existem duas âncoras.
     */
    private function normaliseAnchoredRequest(Request $request): void
    {
        $request->merge([
            'target_type' => InterventionTargetType::Student->value,
            'enrollment_ids' => [],
            'domain_relation' => InterventionDomainRelation::None->value,
            'available_for_reports' => false,
        ]);
        ($request->isJson() ? $request->json() : $request->request)->remove('domain_id');
    }

    /**
     * O âmbito de aplicação: o contexto curto, as disciplinas da organização (nenhuma
     * = todas) e os profissionais que também a implementam — só quem acompanha hoje o
     * aluno ou leciona uma turma em que ele está (ou quem a medida já nomeava, para
     * uma edição nunca falhar por alguém ter saído).
     *
     * @return array{application_context: string|null, class_guidance: string|null, subject_ids: list<int>, responsible_ids: list<int>}
     */
    private function validateAnchoredExtras(Request $request, Student $student, ?Intervention $existing): array
    {
        $validated = $request->validate([
            'application_context' => ['nullable', 'string', 'max:200'],
            // «Adaptações necessárias em aula»: o que fazer em aula, curto e em linguagem
            // simples — o que os professores da turma leem primeiro.
            'class_guidance' => ['nullable', 'string', 'max:300'],
            'subject_ids' => ['sometimes', 'array', 'max:30'],
            'subject_ids.*' => ['integer', 'distinct', new BelongsToCurrentOrganization(Subject::class, 'id', fn ($query) => $query->forSchool())],
            'responsible_ids' => ['sometimes', 'array', 'max:20'],
            'responsible_ids.*' => ['integer', 'distinct'],
        ]);

        /** @var list<int> $responsibleIds */
        $responsibleIds = array_values(array_map('intval', $validated['responsible_ids'] ?? []));

        if ($responsibleIds !== []) {
            $eligible = $this->eligibleResponsibles($student)->modelKeys();

            if ($existing !== null) {
                $eligible = [...$eligible, ...$existing->responsibles()->pluck('users.id')->all()];
            }

            $eligible = array_map('intval', $eligible);

            if (array_diff($responsibleIds, $eligible) !== []) {
                throw ValidationException::withMessages([
                    'responsible_ids' => __('Só pode nomear profissionais que acompanham este aluno ou lecionam uma turma dele.'),
                ]);
            }
        }

        return [
            'application_context' => $this->resolveFreeText($validated['application_context'] ?? null),
            'class_guidance' => $this->resolveFreeText($validated['class_guidance'] ?? null),
            'subject_ids' => array_values(array_map('intval', $validated['subject_ids'] ?? [])),
            'responsible_ids' => $responsibleIds,
        ];
    }

    /**
     * Quem pode ser nomeado responsável: quem acompanha hoje o aluno e quem leciona
     * (sem ser observador) uma turma em que ele está inscrito. Só desta organização.
     *
     * @return Collection<int, User>
     */
    private function eligibleResponsibles(Student $student): Collection
    {
        $accompanying = Accompaniment::query()->current()->where('student_id', $student->getKey())->select('user_id');
        $teaching = DB::table('class_teachers')
            ->where('role', '!=', 'observer')
            ->whereIn('class_id', Enrollment::query()
                ->inSchool()
                ->where('student_id', $student->getKey())
                ->where('status', EnrollmentStatus::Active)
                ->select('class_id'))
            ->select('user_id');

        return User::query()
            ->where(fn (Builder $query) => $query
                ->whereIn('users.id', $accompanying)
                ->orWhereIn('users.id', $teaching))
            ->orderBy('name')
            ->get(['users.id', 'users.name']);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  array<string, string|null>  $reasoning
     * @param  array{application_context: string|null, class_guidance: string|null, subject_ids: list<int>, responsible_ids: list<int>}  $extras
     * @return array<string, mixed>
     */
    private function anchoredAttributes(array $validated, array $reasoning, InterventionType $type, array $extras): array
    {
        return [
            ...$reasoning,
            'review_on' => $validated['review_on'] ?? null,
            'expected_end_on' => $validated['expected_end_on'] ?? null,
            'purpose' => $this->resolvePurpose($validated),
            'frequency' => $this->resolveFreeText($validated['frequency'] ?? null),
            'tracking_indicator' => $this->resolveFreeText($validated['tracking_indicator'] ?? null),
            'application_context' => $extras['application_context'],
            'class_guidance' => $extras['class_guidance'],
            'enrollment_id' => null,
            'academic_period_id' => null,
            'domain_id' => null,
            'target_type' => InterventionTargetType::Student,
            'intervention_type' => $type,
            'domain_relation' => InterventionDomainRelation::None,
            'title' => $reasoning['strategy_label'] ?? $type->label(),
            'description' => $validated['description'] ?? null,
            'started_on' => $validated['started_on'],
            // Nunca alimenta relatórios: o que se regista no acompanhamento não sai por
            // documentos da turma (D9).
            'available_for_reports' => false,
            'include_in_report' => false,
        ];
    }

    /**
     * @param  array{application_context: string|null, class_guidance: string|null, subject_ids: list<int>, responsible_ids: list<int>}  $extras
     */
    private function syncAnchoredLists(Intervention $intervention, array $extras): void
    {
        $intervention->subjects()->sync($extras['subject_ids']);
        $intervention->responsibles()->sync($extras['responsible_ids']);
    }

    private function authorizeWrite(User $user, Intervention $intervention): void
    {
        abort_unless($intervention->isStudentAnchored() && $this->measureAccess->mayWrite($user, $intervention), 404);
    }

    /**
     * A apresentação partilhada (a mesma de uma medida da turma), com o que só uma
     * medida ancorada no aluno tem: o âmbito, os responsáveis e o estado da âncora.
     *
     * @return array<string, mixed>
     */
    private function presentAnchored(Intervention $intervention, Student $student, User $viewer): array
    {
        $live = $this->measureAccess->isLive($intervention);
        $anchor = $intervention->accompaniment;

        return [
            ...$this->presentIntervention($intervention),
            'target_label' => $student->identificationLabel(),
            'target_enrollment_ulid' => null,
            'anchor' => 'accompaniment',
            'application_context' => $intervention->application_context,
            'class_guidance' => $intervention->class_guidance,
            'subject_ids' => $intervention->subjects->modelKeys(),
            'subject_names' => $intervention->subjects->pluck('name')->values()->all(),
            'responsible_ids' => $intervention->responsibles->modelKeys(),
            'responsible_names' => $intervention->responsibles->pluck('name')->values()->all(),
            'is_live' => $live,
            'anchor_professional' => $anchor instanceof Accompaniment
                ? ((int) $anchor->user_id === (int) $viewer->getKey() ? (string) $viewer->name : $anchor->professional?->name)
                : null,
            'anchor_ended_on' => $anchor instanceof Accompaniment && ! $live ? ($anchor->ends_on ?? $anchor->ended_at)?->toDateString() : null,
            // «Desde o início desta medida» (§10.1): as sessões ligadas e, só a quem leciona a
            // turma do aluno, os elementos de avaliação.
            'since_start_href' => $intervention->status->isOpen() && app(AssessmentAdaptations::class)->isAdaptation($intervention)
                ? route('accompaniment.measures.since-start', $intervention->ulid)
                : null,
            // O que se mostra ao lado de uma revisão (E17, P5), pedido quando se abre.
            'review_context_href' => route('accompaniment.measures.review-context', $intervention->ulid),
            'can_write' => $live,
            'can_continue' => ! $live && $intervention->status->isOpen(),
        ];
    }

    /**
     * IDS E DECISÕES, NUNCA PALAVRAS: o resumo é uma frase fixa, sem o título (que
     * pode ser escrito pelo profissional) nem a identificação do aluno.
     *
     * @param  array<string, mixed>  $properties
     */
    private function recordAnchored(string $event, Intervention $intervention, User $user, array $properties = []): void
    {
        $this->audit->record(
            $event,
            $intervention,
            $user,
            summary: __('Medida do acompanhamento de um aluno.'),
            properties: [
                ...$properties,
                ...InterventionAuditProperties::base($intervention),
            ],
        );
    }

    protected function user(): User
    {
        /** @var User $user */
        $user = request()->user();

        return $user;
    }
}
