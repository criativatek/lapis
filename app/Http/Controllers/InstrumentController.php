<?php

namespace App\Http\Controllers;

use App\Actions\AssessmentProfiles\DescribeProfileRequirement;
use App\Actions\Sharing\CrossAccountShares;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Http\Requests\Assessment\UpdateInstrumentItemNotesRequest;
use App\Http\Requests\InstrumentRequest;
use App\Models\AcademicPeriod;
use App\Models\CrossAccountShare;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentGroup;
use App\Models\InstrumentItem;
use App\Models\InstrumentOrigin;
use App\Models\InstrumentOriginType;
use App\Models\InstrumentStatus;
use App\Models\InstrumentStudentComment;
use App\Models\InstrumentType;
use App\Models\ResultState;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\User;
use App\Policies\SchoolClassPolicy;
use App\Services\Assessment\Analysis\BuildResultsAnalysis;
use App\Services\Assessment\Analysis\InstrumentResultsContext;
use App\Services\Assessment\AssignGroupDomains;
use App\Services\Assessment\CompleteCorrection;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\InstrumentCompleteness;
use App\Services\Assessment\InstrumentEligibility;
use App\Services\Assessment\InstrumentPointsSummary;
use App\Services\Assessment\InstrumentStructureLock;
use App\Services\Assessment\RecordScores;
use App\Services\Assessment\RemovedDomainContext;
use App\Services\Assessment\WriteInstrumentResults;
use App\Services\Audit\AuditLog;
use App\Services\Import\Correction\WriteLapisGrid;
use App\Services\Interventions\ElementAdaptations;
use App\Support\Assessment\CorrectionWorkflowException;
use App\Support\Assessment\EnrollmentNotAcceptingAssessmentsException;
use App\Support\Assessment\InstrumentImpactConfirmationRequired;
use App\Support\Assessment\InstrumentValidationException;
use App\Support\Assessment\ScoreExceedsMaximumException;
use App\Support\Help\HelpArticle;
use App\Support\Help\HelpCenter;
use App\Support\Sharing\CrossAccountSharePresenter;
use App\Support\Sharing\InstrumentSharing;
use App\Support\Sharing\MaterialSharing;
use App\Support\Tenancy\CurrentOrganization;
use App\Support\Usage\UsageEventType;
use App\Support\Usage\UsageRecorder;
use App\Support\Usage\UsageSnapshots;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class InstrumentController extends Controller
{
    use RefusesDuringImpersonation;

    public function __construct(
        protected InstrumentBuilder $builder,
        protected HelpCenter $helpCenter,
        protected AuditLog $audit,
        protected BuildResultsAnalysis $resultsAnalysis,
        protected InstrumentPointsSummary $pointsSummary,
        protected InstrumentEligibility $eligibility,
        protected RemovedDomainContext $removedDomains,
        protected ElementAdaptations $elementAdaptations,
        protected InstrumentSharing $sharing,
    ) {}

    public function index(): Response
    {
        $instruments = Instrument::query()
            ->whereHas('schoolClass.teachers', fn ($query) => $query->whereKey($this->user()->getKey()))
            ->with(['schoolClass', 'type', 'academicPeriod'])
            ->withCount('items')
            ->orderByDesc('applied_on')
            ->get();

        // Uma só consulta às permissões para todas as turmas da lista (e não uma por turma).
        $abilities = app(SchoolClassPolicy::class)->abilitiesForMany(
            $this->user(),
            $instruments->pluck('schoolClass')->unique('id'),
        );

        $instruments = $instruments
            ->map(fn (Instrument $instrument) => [
                'ulid' => $instrument->ulid,
                'title' => $instrument->title,
                'class_label' => $instrument->schoolClass->label,
                'type' => $instrument->type->name,
                'period' => $instrument->academicPeriod->label,
                'applied_on' => $instrument->applied_on->toDateString(),
                'status_label' => $instrument->status->label(),
                'status' => $instrument->status->value,
                'counts' => $this->eligibility->isConfiguredToCount($instrument),
                'items_count' => $instrument->items_count,
                // Um rascunho só se abre para editar, e isso é avaliar (a política, uma pergunta por turma).
                'can_edit' => (bool) ($abilities[$instrument->class_id]['canAssess'] ?? false),
            ]);

        return Inertia::render('instruments/Index', ['instruments' => $instruments]);
    }

    /**
     * The optional ?period=<id> query param lets a caller that already knows
     * the period (Avaliações' class picker, carrying its own active period
     * filter) skip re-asking the teacher — reused, not duplicated, by
     * InstrumentForm's defaultAcademicPeriodId prop. Silently ignored rather
     * than rejected when absent, malformed, or naming a period outside this
     * class's own academic year: it is a convenience default, not a
     * requirement, and the dropdown still works normally either way.
     */
    public function create(Request $request, SchoolClass $class): Response
    {
        Gate::authorize('assess', $class);

        $requestedPeriodId = $request->query('period') !== null ? (int) $request->query('period') : null;
        $defaultAcademicPeriodId = $requestedPeriodId !== null
            && AcademicPeriod::where('academic_year_id', $class->academic_year_id)->whereKey($requestedPeriodId)->exists()
                ? $requestedPeriodId
                : null;

        $importable = $this->importableInstrumentsFor($class);
        $shared = $this->sharedInstrumentsFor($request, $class, array_column($importable, 'ulid'));

        return Inertia::render('instruments/Create', [
            'schoolClass' => ['ulid' => $class->ulid, 'label' => $class->label],
            ...$this->formOptions($class),
            'importableInstruments' => $importable,
            // P8.1: os conteúdos/aprendizagens já usados, para a linha «Conteúdo» de cada questão.
            'contentSuggestions' => $this->contentSuggestions($class),
            // «Partilhados comigo»: elementos que colegas da escola partilharam, para copiar a
            // estrutura para esta turma. Os que já estão na lista acima não se repetem. A chave só
            // existe quando há algo a mostrar: sem partilhas, a página fica exatamente como era.
            ...($shared === [] ? [] : ['sharedInstruments' => $shared]),
            // «Copiar para uma turma» a partir de «Partilhados comigo» (`?partilha=<ulid>`): a partilha
            // já vem escolhida na caixa de importação. Só se estiver na lista acima.
            ...($this->preselectedShare($request, $shared) === null ? [] : ['preselectedShare' => $this->preselectedShare($request, $shared)]),
            'defaultAcademicPeriodId' => $defaultAcademicPeriodId,
            // bc-10: o período que contém hoje, enquanto o elemento não tem data.
            'today' => now()->toDateString(),
            'defaultCreationMode' => 'quick',
            // Sem perfil não há domínios: o formulário mostra no topo o que falta e
            // como se resolve, sem sair dele (F1). Com perfil, nada.
            'profileRequirement' => $class->assessment_profile_version_id === null
                ? app(DescribeProfileRequirement::class)->handle($class, $this->user(), "/classes/{$class->ulid}/instruments/create")
                : null,
            // "Precisa de ajuda?" (A2, Onboarding & Help) — one of the 3 pages
            // the brief names explicitly.
            'helpArticles' => $this->helpCenter->forContext('instruments.create')
                ->map(fn (HelpArticle $article): array => $article->toArray())
                ->values()
                ->all(),
        ]);
    }

    /**
     * The front door into creation when no class is already known from
     * context — reached from Elementos de Avaliação's own "+ Novo elemento
     * de avaliação" button, before any specific class has been chosen.
     * Authorization here is deliberately generic (mirrors
     * ClassController::index's own viewAny check): any authenticated member
     * of the tenant may reach the picker and see their own classes listed.
     * The real per-class authorization is untouched and still runs, exactly
     * as before, once the teacher's choice lands them on create() above via
     * a normal GET navigation — this method never itself creates anything
     * and never accepts a class id from the request.
     */
    public function createChoosingClass(Request $request): Response
    {
        Gate::authorize('viewAny', SchoolClass::class);

        // Só as turmas onde se pode criar um elemento: não as que só se observa nem as arquivadas.
        $classes = SchoolClass::query()
            ->writtenBy($this->user())->inSchool()
            ->notArchived()
            ->orderBy('label')
            ->get(['ulid', 'label'])
            ->map(fn (SchoolClass $class) => ['ulid' => $class->ulid, 'label' => $class->label])
            ->all();

        return Inertia::render('instruments/Create', [
            'schoolClass' => null,
            'classes' => $classes,
        ]);
    }

    public function store(InstrumentRequest $request, SchoolClass $class, UsageRecorder $usage): RedirectResponse
    {
        Gate::authorize('assess', $class);

        // A estrutura veio de um elemento partilhado por um colega: uma sessão de suporte não copia
        // (ficaria em nome da pessoa). Uma partilha retirada depois de a página abrir não impede de
        // guardar — o trabalho no ecrã nunca se perde — e a cópia fica registada com esse estado.
        // Uma ulid que não é de uma partilha recebida pelo próprio é ignorada, sem dizer porquê.
        $share = null;
        $accountShare = null;
        $sharedSource = $request->validated('shared_source');

        if (is_string($sharedSource) && $sharedSource !== '') {
            $this->refuseDuringImpersonation($request);
            $share = $this->sharing->receivedShare($this->user(), $sharedSource, includeInactive: true);

            // Ou a fotografia de um elemento partilhado por outro utilizador do Lapispro (aceite).
            // Os ULID das duas tabelas não colidem.
            if ($share === null && MaterialSharing::enabled()) {
                $accountShare = app(CrossAccountShares::class)->receivedForCopy($this->user(), $sharedSource);
            }
        }

        // O elemento, o registo e a origem da cópia gravam-se juntos: se a origem falhar, não fica um
        // elemento sem ela — que, repetido o envio, daria um duplicado.
        try {
            $instrument = DB::transaction(function () use ($request, $class, $share, $accountShare): Instrument {
                $instrument = $this->builder->create(
                    $class,
                    $this->attributesForSubmission($request),
                    $request->validated('items'),
                    $request->validated('groups') ?? [],
                );

                $this->audit->record(
                    'instrument.created',
                    $instrument,
                    $this->user(),
                    "Elemento de avaliação «{$instrument->title}» criado — {$class->label}.",
                    ['class_id' => $class->id, 'instrument_id' => $instrument->id]
                        + ($share === null ? [] : ['source_share_id' => $share->id])
                        + ($accountShare === null ? [] : ['source_cross_account_share_id' => $accountShare->id]),
                );

                if ($share !== null) {
                    $this->sharing->recordCopy($this->user(), $share, $instrument);

                    $origin = new InstrumentOrigin;
                    $origin->forceFill([
                        'instrument_id' => $instrument->getKey(),
                        'origin_type' => InstrumentOriginType::MaterialShare,
                        'origin_id' => $share->getKey(),
                        'created_at' => now(),
                    ])->save();
                }

                if ($accountShare !== null) {
                    app(CrossAccountShares::class)->recordCopy($this->user(), $accountShare, $instrument);
                }

                return $instrument;
            });
        } catch (InstrumentValidationException $exception) {
            return back()->withErrors(['items' => $exception->getMessage()])->withInput();
        }

        $usage->action(UsageEventType::InstrumentCreated, $instrument);

        $prepared = $instrument->status === InstrumentStatus::Prepared;
        Inertia::flash('toast', ['type' => 'success', 'message' => $prepared
            ? 'Grelha de correção preparada para lançar resultados.'
            : 'Grelha guardada. Pode continuar a preparação mais tarde.']);

        return $prepared ? to_route('instruments.show', $instrument->ulid) : to_route('instruments.edit', $instrument->ulid);
    }

    /**
     * The correction grid, as a spreadsheet the teacher fills in offline.
     *
     * Generated from THIS instrument and THIS class, so it already carries the
     * students and the questions and needs no configuring when it comes back.
     * The same authorisation as viewing the grid on screen, because it contains
     * exactly what that screen contains.
     */
    public function downloadGrid(Instrument $instrument, WriteLapisGrid $writer): BinaryFileResponse
    {
        Gate::authorize('view', $instrument->schoolClass);
        abort_if($instrument->status === InstrumentStatus::Draft, 409, 'A grelha de correção ainda está em preparação.');

        $path = (string) tempnam(sys_get_temp_dir(), 'lapis-grid-');
        $writer->write($instrument, $path);

        // Removed as soon as it has been sent: it holds the class's names, and
        // a temporary directory is not where those live.
        return response()->download($path, $writer->filename($instrument))->deleteFileAfterSend(true);
    }

    /**
     * The corrected grid as a spreadsheet: the marks each student was given and
     * the domain and final results the screen shows. The counterpart of
     * downloadGrid(), which is the blank form; this one is never imported.
     * Same authorisation as the grid on screen, because it contains exactly it.
     */
    public function downloadResults(Instrument $instrument, WriteInstrumentResults $writer): BinaryFileResponse
    {
        Gate::authorize('view', $instrument->schoolClass);
        abort_if($instrument->status === InstrumentStatus::Draft, 409, 'A grelha de correção ainda está em preparação.');
        abort_if($instrument->status === InstrumentStatus::Cancelled, 409, 'Este elemento de avaliação foi anulado: não tem resultados.');

        $path = (string) tempnam(sys_get_temp_dir(), 'lapis-results-');
        $writer->write($instrument, $path);

        return response()->download($path, $writer->filename($instrument))->deleteFileAfterSend(true);
    }

    public function edit(Instrument $instrument): Response
    {
        Gate::authorize('assess', $instrument->schoolClass);
        $this->ensureNotCancelled($instrument);

        $instrument->load(['items.domainAllocations', 'groups', 'schoolClass']);

        // Items address their group by position in this list, so the two travel
        // together and the client never has to know database ids.
        $groups = $instrument->groups->values();
        $groupIndexById = $groups->mapWithKeys(
            fn (InstrumentGroup $group, int $index) => [$group->id => $index],
        )->all();

        return Inertia::render('instruments/Edit', [
            ...$this->assessmentAdaptationsProp($instrument, $this->elementAdaptations->read($instrument->schoolClass, $instrument->applied_on, $this->user(), $instrument)),
            'can_delete' => ! $this->hasRecordedResults($instrument),
            // P8.1: os conteúdos/aprendizagens já usados, para a linha «Conteúdo» de cada questão.
            'contentSuggestions' => $this->contentSuggestions($instrument->schoolClass),
            // R7: porque é que a cotação não pode mudar agora (null = pode).
            // Só avisa, logo à entrada; quem recusa é o InstrumentBuilder.
            'structure_lock' => app(InstrumentStructureLock::class)->reason($instrument),
            'can_reopen' => app(InstrumentStructureLock::class)->canBeReopened($instrument) && Gate::allows('assess', $instrument->schoolClass),
            'instrument' => [
                'ulid' => $instrument->ulid,
                'title' => $instrument->title,
                'academic_period_id' => $instrument->academic_period_id,
                'instrument_type_id' => $instrument->instrument_type_id,
                'applied_on' => $instrument->applied_on->toDateString(),
                'status' => $instrument->status->value,
                'purpose' => $instrument->purpose,
                'counts_toward_classification' => $this->eligibility->isConfiguredToCount($instrument),
                'total_points' => $instrument->total_points === null ? null : (float) $instrument->total_points,
                'allow_bonus' => $instrument->allow_bonus,
                'groups' => $groups->map(fn (InstrumentGroup $group) => [
                    'ulid' => $group->ulid,
                    'label' => $group->label,
                ])->all(),
                'items' => $instrument->items->map(fn (InstrumentItem $item) => [
                    'ulid' => $item->ulid,
                    'group_index' => $groupIndexById[$item->instrument_group_id] ?? 0,
                    'code' => $item->code,
                    'label' => $item->label ?? '',
                    'criterion_note' => $item->criterion_note,
                    'points_possible' => $item->points_possible === null ? null : (float) $item->points_possible,
                    'is_bonus' => $item->is_bonus,
                    'has_scores' => $item->scores()->exists(),
                    'domains' => $item->domainAllocations->map(fn ($allocation) => [
                        'domain_id' => $allocation->domain_id,
                        'allocation_percent' => (float) $allocation->allocation_percent,
                    ])->all(),
                ]),
            ],
            'schoolClass' => ['ulid' => $instrument->schoolClass->ulid, 'label' => $instrument->schoolClass->label],
            ...$this->formOptions($instrument->schoolClass, $this->removedDomainOptions($instrument)),
        ]);
    }

    public function update(InstrumentRequest $request, Instrument $instrument, UsageRecorder $usage): RedirectResponse
    {
        Gate::authorize('assess', $instrument->schoolClass);
        $this->ensureNotCancelled($instrument);

        // O instrumento, os grupos e os itens (conteúdo, não ids) antes de
        // escrever: o construtor pode recriar itens com ids novos.
        $before = $usage->snapshot(fn (): array => UsageSnapshots::instrument($instrument->getKey()));

        try {
            $this->builder->update(
                $instrument,
                $this->attributesForSubmission($request, $instrument),
                $request->validated('items'),
                // The Form Request rejects foreign group identities. This
                // remains a defence-in-depth filter for non-HTTP callers.
                $this->groupsOfThisInstrument($instrument, $request->validated('groups') ?? []),
                // R7: a change that moves results is only applied once the
                // teacher confirmed exactly the impact they were shown.
                requireImpactConfirmation: true,
                impactFingerprint: $request->validated('impact_fingerprint'),
            );
        } catch (InstrumentImpactConfirmationRequired $exception) {
            // Nothing was written: the screen shows who and what changes, and
            // saving again with this fingerprint applies exactly that.
            return $this->impactConfirmationRequired($exception)->withInput();
        } catch (InstrumentValidationException $exception) {
            return back()->withErrors(['items' => $exception->getMessage()])->withInput();
        }

        $change = $this->builder->lastChange;

        $instrument->refresh();

        $after = $usage->snapshot(fn (): array => UsageSnapshots::instrument($instrument->getKey()));

        if ($usage->changed($before, $after)) {
            $usage->action(UsageEventType::InstrumentUpdated, $instrument);
        }

        // T4: o que entra no cálculo, antes e depois, e quantos alunos viram um
        // resultado mudar — só quando algo disso mudou. Sem nomes nem notas.
        $this->audit->record(
            'instrument.updated',
            $instrument,
            $this->user(),
            Str::limit($change !== null && $change['affected_enrollment_count'] > 0
                ? "Elemento de avaliação «{$instrument->title}» alterado — {$instrument->schoolClass->label}. Cotação ou configuração corrigida: resultados de {$change['affected_enrollment_count']} aluno(s) alterados, com confirmação."
                : "Elemento de avaliação «{$instrument->title}» alterado — {$instrument->schoolClass->label}.", 250),
            [
                'class_id' => $instrument->class_id,
                'instrument_id' => $instrument->id,
                ...($change === null ? [] : [
                    'structure_changed' => true,
                    'structure_before' => $change['structure_before'],
                    'structure_after' => $change['structure_after'],
                    'affected_enrollment_count' => $change['affected_enrollment_count'],
                    'changed_result_count' => $change['changed_result_count'],
                    'impact_fingerprint' => $change['impact_fingerprint'],
                ]),
            ],
        );

        // Only a draft is still being prepared, so only a draft goes back to the
        // editor with «continue later». Prepared, or already in use (in
        // correction, concluded…): the teacher edited a live element and goes
        // back to its grid, with a message that does not talk about preparation.
        Inertia::flash('toast', ['type' => 'success', 'message' => match ($instrument->status) {
            InstrumentStatus::Draft => 'Grelha guardada. Pode continuar a preparação mais tarde.',
            InstrumentStatus::Prepared => 'Grelha de correção preparada para lançar resultados.',
            default => 'Alterações guardadas.',
        }]);

        return $instrument->status === InstrumentStatus::Draft
            ? to_route('instruments.edit', $instrument->ulid)
            : to_route('instruments.show', $instrument->ulid);
    }

    /**
     * Strips any group ulid that is not this instrument's own — an IDOR guard
     * the Form Request cannot make, since it validates the field in isolation.
     * A foreign ulid becomes a new group rather than silently stealing another
     * instrument's section.
     *
     * @param  list<array<string, mixed>>  $groups
     * @return list<array<string, mixed>>
     */
    protected function groupsOfThisInstrument(Instrument $instrument, array $groups): array
    {
        $own = $instrument->groups()->pluck('ulid')->all();

        return array_map(function (array $group) use ($own): array {
            if (isset($group['ulid']) && ! in_array($group['ulid'], $own, true)) {
                $group['ulid'] = null;
            }

            return $group;
        }, $groups);
    }

    public function cancel(Request $request, Instrument $instrument): RedirectResponse
    {
        Gate::authorize('assess', $instrument->schoolClass);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        if ($instrument->status === InstrumentStatus::Cancelled) {
            return back()->withErrors(['reason' => 'Este elemento de avaliação já está anulado.']);
        }

        $instrument->update([
            'status_before_cancellation' => $instrument->status->value,
            'status' => InstrumentStatus::Cancelled,
            'cancelled_at' => now(),
            'cancelled_by' => $this->user()->id,
            'cancellation_reason' => $data['reason'],
        ]);

        $this->audit->record(
            'instrument.cancelled',
            $instrument,
            $this->user(),
            "Elemento de avaliação «{$instrument->title}» anulado — {$instrument->schoolClass->label}.",
            ['class_id' => $instrument->class_id, 'instrument_id' => $instrument->id],
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Elemento de avaliação anulado.']);

        return back();
    }

    /**
     * Who may authorise scores for a student who left, and the page where it is
     * done: the class page for a personal organization, the head-of-organization
     * page in an institution. A member who cannot grant gets the sentence that
     * says who can.
     *
     * @return array{can_grant: bool, granted_by_owner: bool, url: string}
     */
    protected function enrollmentExceptionsHint(Instrument $instrument): array
    {
        $class = $instrument->schoolClass;
        $canGrant = Gate::allows('grantEnrollmentExceptions', $class);
        $isPersonal = $class->organization->isPersonal();

        return [
            'can_grant' => $canGrant,
            'granted_by_owner' => ! $canGrant && ! $isPersonal,
            'url' => $canGrant && ! $isPersonal
                ? route('classes.enrollment-exceptions.index', $class, false)
                : route('classes.show', $class, false),
        ];
    }

    /**
     * What the grid needs to know about the correction workflow: whether it is
     * closed (so the cells are read-only), whether it may be closed, and — when
     * it may not — why, so the disabled button can say so instead of sitting
     * there grey and mute.
     *
     * @return array<string, mixed>
     */
    protected function correctionWorkflowState(Instrument $instrument): array
    {
        $progress = app(InstrumentCompleteness::class)->for($instrument);
        $completion = app(InstrumentCompleteness::class)->completion($instrument);
        $inCorrection = $instrument->status === InstrumentStatus::InCorrection;

        return [
            'is_completed' => $instrument->status === InstrumentStatus::Completed,
            // «Só faltam bónus» keeps the button available: it opens the
            // confirmation instead of being refused (decision of 23/12/2026).
            'can_complete' => $inCorrection && $completion['state'] !== InstrumentCompleteness::COMPLETION_BLOCKED,
            // One source for «por avaliar»: students with MANDATORY questions
            // still to decide (bonus cells are counted in `completion`).
            'pending_count' => $completion['mandatory_pending_students'] + $completion['under_review_students'],
            'completion' => [
                'state' => $completion['state'],
                'mandatory_pending_students' => $completion['mandatory_pending_students'],
                'bonus_pending_students' => $completion['bonus_pending_students'],
                'bonus_pending_cells' => $completion['bonus_pending_cells'],
                'bonus_pending' => $completion['bonus_pending'],
                'bonus_fingerprint' => $completion['bonus_fingerprint'],
            ],
            'applicable_count' => $progress['applicable'],
            'completed_count' => $progress['completed'],
            'completed_at' => $instrument->completed_at?->toDateTimeString(),
            // WHO is missing, not merely how many. A count leaves the teacher to
            // walk thirty rows looking for the one that is empty; the names turn
            // the refusal into something they can act on directly.
            'pending_students' => $this->pendingStudentNames($instrument),
        ];
    }

    /**
     * @return list<string>
     */
    protected function pendingStudentNames(Instrument $instrument): array
    {
        // The same students the «por avaliar» count is about: mandatory questions
        // still open (or under review). Bonus-only students are not «por avaliar»
        // any more — the conclusion asks about them in its own dialog.
        $enrollmentIds = app(InstrumentCompleteness::class)->completion($instrument)['blocking_enrollment_ids'];

        if ($enrollmentIds === []) {
            return [];
        }

        $enrollments = Enrollment::query()
            ->whereIn('id', $enrollmentIds)
            ->with('student.identity')
            ->inClassOrder()
            ->get();

        $names = [];

        foreach ($enrollments as $enrollment) {
            $names[] = optional($enrollment->student->identity)->display_name ?? '(sem identidade)';
        }

        return $names;
    }

    /**
     * The teacher declaring the correction finished. Saving never does this on
     * its own — a partially corrected instrument must be able to be saved and
     * come back to later.
     */
    public function completeCorrection(Request $request, Instrument $instrument, CompleteCorrection $workflow): RedirectResponse
    {
        Gate::authorize('assess', $instrument->schoolClass);

        $data = $request->validate([
            'confirm_empty_bonus' => ['sometimes', 'boolean'],
            'bonus_fingerprint' => ['nullable', 'string', 'size:64'],
        ]);

        try {
            $workflow->complete($instrument, $this->user(), (bool) ($data['confirm_empty_bonus'] ?? false), $data['bonus_fingerprint'] ?? null);
        } catch (CorrectionWorkflowException $exception) {
            return back()->withErrors(['status' => $exception->getMessage()]);
        }

        $this->audit->record(
            'instrument.correction_completed',
            $instrument,
            $this->user(),
            // audit_events.summary is 255 characters; a 200-character title plus
            // the bonus sentence would not fit (MySQL refuses, SQLite would not).
            Str::limit($workflow->bonusCellsRecorded > 0
                ? "Correção de «{$instrument->title}» concluída — {$instrument->schoolClass->label}. {$workflow->bonusCellsRecorded} célula(s) de bónus vazia(s) registada(s) como «sem bónus atribuído»."
                : "Correção de «{$instrument->title}» concluída — {$instrument->schoolClass->label}.", 250),
            ['class_id' => $instrument->class_id, 'instrument_id' => $instrument->id, 'bonus_cells_recorded_without_bonus' => $workflow->bonusCellsRecorded],
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Correção concluída.']);

        return back();
    }

    public function reopenCorrection(Instrument $instrument, CompleteCorrection $workflow): RedirectResponse
    {
        Gate::authorize('assess', $instrument->schoolClass);

        try {
            $workflow->reopen($instrument, $this->user());
        } catch (CorrectionWorkflowException $exception) {
            return back()->withErrors(['status' => $exception->getMessage()]);
        }

        $kept = $workflow->bonusCellsKeptForFormerStudents;

        $this->audit->record(
            'instrument.correction_reopened',
            $instrument,
            $this->user(),
            Str::limit($kept > 0
                ? "Correção de «{$instrument->title}» reaberta — {$instrument->schoolClass->label}. {$kept} célula(s) «sem bónus atribuído» de aluno(s) que saíram da turma ficaram como estavam."
                : "Correção de «{$instrument->title}» reaberta — {$instrument->schoolClass->label}.", 250),
            ['class_id' => $instrument->class_id, 'instrument_id' => $instrument->id, 'bonus_cells_kept_for_former_students' => $kept],
        );

        // T5: dito, nunca em silêncio — a célula de quem saiu não se reescreve.
        Inertia::flash('toast', ['type' => 'success', 'message' => $kept > 0
            ? "Correção reaberta. {$kept} célula(s) de bónus de aluno(s) que já saíram da turma ficaram como «sem bónus atribuído»: o registo de quem saiu não se altera."
            : 'Correção reaberta.']);

        return back();
    }

    public function revertCancellation(Instrument $instrument): RedirectResponse
    {
        Gate::authorize('assess', $instrument->schoolClass);

        if ($instrument->status !== InstrumentStatus::Cancelled) {
            return back()->withErrors(['status' => 'Este elemento de avaliação não está anulado.']);
        }

        $instrument->update([
            'status' => $instrument->status_before_cancellation,
            'status_before_cancellation' => null,
            'cancelled_at' => null,
            'cancelled_by' => null,
            'cancellation_reason' => null,
        ]);

        $this->audit->record(
            'instrument.cancellation_reverted',
            $instrument,
            $this->user(),
            "Anulação de «{$instrument->title}» revertida — {$instrument->schoolClass->label}.",
            ['class_id' => $instrument->class_id, 'instrument_id' => $instrument->id],
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Anulação revertida.']);

        return back();
    }

    /**
     * The grading grid: students in rows, items in columns (§12.4).
     */
    public function show(Instrument $instrument, AssignGroupDomains $domainAssignment): Response|RedirectResponse
    {
        Gate::authorize('view', $instrument->schoolClass);

        if ($instrument->status === InstrumentStatus::Draft) {
            return to_route('instruments.edit', $instrument->ulid);
        }

        $instrument->load(['items.domainAllocations.domain', 'groups', 'schoolClass', 'academicPeriod', 'type']);

        // As secções do teste (os grupos de um Intuitivo importado, por exemplo): a grelha agrupa as
        // perguntas por elas e mostra o subtotal de cada uma. Cada pergunta indica o grupo pela
        // POSIÇÃO nesta lista, como na edição — o cliente nunca vê ids da base de dados.
        $groups = $instrument->groups->values();
        $groupIndexById = $groups->mapWithKeys(
            fn (InstrumentGroup $group, int $index) => [$group->id => $index],
        )->all();

        $enrollments = $instrument->schoolClass->enrollments()
            ->with('student.identity')
            ->inClassOrder()
            ->get();

        // Only the cells that exist — an absent row means "por avaliar" and the
        // grid renders it empty rather than the backend inventing blanks.
        //
        // ONE CONSISTENT READ: the cells, the engine's domains and the classification of the element are read
        // in one transaction, so that (on MySQL, REPEATABLE READ) a mark saved in between cannot make the
        // grid's columns describe two different states of the grid.
        [$scoreRecords, $officialCells, $pointSummaries] = DB::transaction(function () use ($instrument, $enrollments): array {
            $scoreRecords = StudentItemScore::where('instrument_id', $instrument->id)->get();
            $resultsContext = new InstrumentResultsContext($instrument);
            $officialCells = $this->resultsAnalysis->officialCellsFor($resultsContext);

            return [
                $scoreRecords,
                $officialCells,
                $this->pointsSummary->forInstrument($instrument, $enrollments, $scoreRecords, $resultsContext, InstrumentPointsSummary::profileDomainIdsOf($instrument)),
            ];
        });
        $scores = $scoreRecords
            ->map(fn (StudentItemScore $score) => [
                'enrollment_id' => $score->enrollment_id,
                'instrument_item_id' => $score->instrument_item_id,
                'result_state' => $score->result_state->value,
                'points_earned' => $score->points_earned === null ? null : (float) $score->points_earned,
                'state_reason' => $score->state_reason,
                'lock_version' => $score->lock_version,
            ]);

        // sequence and is_negative travel alongside label/band_min/band_max so
        // the grid can colour a band by its structural position in the scale
        // (§ qualitative tone) rather than by matching its label text — a
        // custom or translated scale must not lose its colour coding just
        // because "Muito Bom" isn't the string on screen.
        $scaleBands = $instrument->schoolClass->profileVersion?->scale
            ?->levels()
            ->whereNotNull('band_min_normalized')
            ->whereNotNull('band_max_normalized')
            ->orderBy('sequence')
            ->get()
            ->map(fn ($level) => [
                'label' => $level->label,
                'band_min' => (string) $level->band_min_normalized,
                'band_max' => (string) $level->band_max_normalized,
                'sequence' => $level->sequence,
                'is_negative' => $level->is_negative,
            ])
            ->all() ?? [];

        // Additive to the grid: the SAME cells Results computes, through the
        // same InstrumentResultsContext + cell() path (BuildResultsAnalysis::
        // officialCells()), so the grid's «Desempenho por domínio»
        // column can never disagree with the Resultados tab for this
        // instrument. Computed for any non-draft instrument (draft already
        // redirected above), including in_correction — the grid needs the
        // working values while correcting; "official" only labels whether the
        // correction is concluded.
        $isConcluded = $instrument->status->isConcluded();
        // Os pontos que contam e o denominador efetivo de cada aluno: a percentagem por pontos da
        // grelha só divide um pelo outro. Os grupos vão pela POSIÇÃO, como nas questões.
        $points = array_map(function (array $summary) use ($groupIndexById): array {
            $byIndex = [];
            foreach ($summary['groups'] as $groupId => $figure) {
                $byIndex[$groupIndexById[$groupId] ?? 0] = $figure;
            }

            return ['groups' => $byIndex] + $summary;
        }, $pointSummaries);
        // Só apresentação: os pesos que o perfil da turma dá a cada domínio (os do cálculo), para o ícone
        // informativo da «Média ponderada dos domínios». Lidos da versão do perfil, nunca escritos aqui.
        $domainWeights = $instrument->schoolClass->profileVersion?->domains()->pluck('weight_percent', 'domain_id') ?? collect();
        $official = [
            'status' => $isConcluded ? 'official' : 'provisional',
            // O estado da correção está identificado ao nível do elemento (selo de estado); o cabeçalho não alterna.
            'label' => 'Desempenho por domínio',
            'threshold' => $this->resultsAnalysis->officialThreshold($instrument),
            ...$officialCells,
            'domains' => array_map(
                fn (array $domain): array => $domain + ['weight_percent' => $domainWeights->has($domain['id']) ? (string) $domainWeights->get($domain['id']) : null],
                $officialCells['domains'],
            ),
            'domain_weight_mode' => $instrument->schoolClass->profileVersion?->domain_weight_mode,
        ];

        $studentComments = InstrumentStudentComment::query()
            ->where('instrument_id', $instrument->getKey())
            ->get()
            ->keyBy('enrollment_id');

        $domainContext = $this->removedDomains->for(
            $instrument->schoolClass,
            $instrument->items->flatMap(fn (InstrumentItem $item) => $item->domainAllocations->pluck('domain_id')),
        );

        $adaptations = $this->elementAdaptations->read($instrument->schoolClass, $instrument->applied_on, $this->user(), $instrument);

        return Inertia::render('instruments/Grid', [
            ...$this->assessmentAdaptationsProp($instrument, $adaptations),
            // Questions without a domain never reach the engine, so a grid full
            // of marks can still say «Por classificar» on every row. The grid
            // says why and offers the one step that fixes it — a domain per
            // section — instead of leaving the teacher to guess.
            'domainAssignment' => $domainAssignment->state($instrument),
            'can_edit' => Gate::allows('assess', $instrument->schoolClass),
            'can_delete' => Gate::allows('assess', $instrument->schoolClass) && ! $this->hasRecordedResults($instrument),
            // «Partilhar com um colega»: as chaves só existem quando a ação se oferece (nunca numa
            // conta pessoal, sem colegas, sem competência ou numa sessão de suporte), para a página
            // ficar exatamente como era nesses casos. Só apresentação; o servidor volta a perguntar.
            ...$this->sharingProp($instrument),
            // E09: who can lift the lock on a former student's row, and where.
            // Presentation only: the policy is asked again on every write.
            'enrollmentExceptions' => $this->enrollmentExceptionsHint($instrument),
            'instrument' => [
                'ulid' => $instrument->ulid,
                'title' => $instrument->title,
                'applied_on' => $instrument->applied_on->toDateString(),
                'status_label' => $instrument->status->label(),
                'status' => $instrument->status->value,
                'cancellation_reason' => $instrument->cancellation_reason,
                'total_points' => $instrument->total_points === null ? null : (float) $instrument->total_points,
                'class_label' => $instrument->schoolClass->label,
                'class_ulid' => $instrument->schoolClass->ulid,
                'period' => $instrument->academicPeriod->label,
                // The same completeness rule the Avaliações page reads, so the
                // button and the progress column can never disagree.
                ...$this->correctionWorkflowState($instrument),
            ],
            'groups' => $groups->map(fn (InstrumentGroup $group) => [
                'ulid' => $group->ulid,
                'label' => $group->label,
            ])->all(),
            'contentSuggestions' => $this->contentSuggestions($instrument->schoolClass),
            'items' => $instrument->items->map(fn (InstrumentItem $item) => [
                'id' => $item->id,
                'ulid' => $item->ulid,
                'group_index' => $groupIndexById[$item->instrument_group_id] ?? 0,
                'code' => $item->code,
                'label' => $item->label,
                // O comentário da questão não vai na grelha (até 10 000 caracteres por questão,
                // e a grelha é a página mais aberta): só se existe. O texto lê-se ao abrir
                // (showItemNote), como o comentário do aluno (F1-B).
                'has_criterion_note' => $item->criterion_note !== null && $item->criterion_note !== '',
                'points_possible' => $item->points_possible === null ? null : (float) $item->points_possible,
                'is_bonus' => $item->is_bonus,
                'domains' => $item->domainAllocations->map(fn ($allocation) => [
                    'domain_id' => (int) $allocation->domain_id,
                    'name' => $allocation->domain->name,
                    'percent' => (float) $allocation->allocation_percent,
                    // Um domínio que a versão do perfil da turma já não tem: as
                    // pontuações ficam, ditas no contexto da versão em que foram dadas.
                    'context_note' => $domainContext[(int) $allocation->domain_id]['note'] ?? null,
                ])->values()->all(),
            ]),
            'students' => $enrollments->map(fn (Enrollment $enrollment) => [
                'enrollment_id' => $enrollment->id,
                'enrollment_ulid' => $enrollment->ulid,
                // O comentário privado do professor sobre este aluno neste
                // elemento (null quando não há). `lock_version` segue com ele.
                'comment' => isset($studentComments[$enrollment->id])
                    ? ['exists' => true, 'lock_version' => $studentComments[$enrollment->id]->lock_version]
                    : null,
                'name' => optional($enrollment->student->identity)->display_name ?? '(sem identidade)',
                // A thumbnail to put a face to the name while correcting; the
                // identity is already eager-loaded, so this adds no query.
                'photo_url' => $enrollment->student->photoUrl(),
                'class_number' => $enrollment->class_number,
                // O marcador junto ao nome: só nas linhas de quem tem adaptações à data
                // do elemento. Informação de trabalho: nunca entra em nenhum cálculo.
                ...(isset($adaptations['markers'][$enrollment->id]) ? ['adaptations' => $adaptations['markers'][$enrollment->id]] : []),
                // The engine derives applicability from these dates (§11.4); the
                // grid shows it so the teacher sees why a cell is not applicable.
                'enrolled_on' => $enrollment->enrolled_on->toDateString(),
                'is_late_entry' => $enrollment->is_late_entry,
                'joined_after_instrument' => $enrollment->enrolled_on->greaterThan($instrument->applied_on),
                // E09: a student who no longer attends keeps every value they
                // have, but the row is read-only unless the instrument is
                // provably older than the exit or an exceptional authorization
                // exists (Enrollment::scoreRefusalFor). RecordScores enforces it
                // regardless; the reason says which case applies.
                'accepts_scores' => $enrollment->acceptsScoresFor($instrument),
                'score_lock_reason' => $enrollment->scoreRefusalFor($instrument->applied_on)?->explain($enrollment),
                'status_label' => $enrollment->status->isCurrent() ? null : $enrollment->status->label(),
                // The discreet «Saiu a …» of a former student whose row is
                // editable only because the instrument predates the exit.
                'left_on_label' => $enrollment->status->isCurrent() ? null : $enrollment->left_on?->format('d/m/Y'),
            ]),
            'scores' => $scores,
            'states' => array_map(
                fn (ResultState $state) => [
                    'value' => $state->value,
                    'label' => $state->label(),
                    'carries_value' => $state->carriesValue(),
                    // Whether this state counts as «the teacher has dealt with
                    // this». Shipped rather than re-listed in the component: the
                    // row marker and the Concluir button have to mean the same
                    // thing by «por avaliar», and a second copy of the list in
                    // TypeScript is a copy that will one day disagree.
                    'resolves' => in_array($state, InstrumentCompleteness::RESOLVED_STATES, true),
                ],
                ResultState::cases(),
            ),
            'scaleBands' => $scaleBands,
            'official' => $official,
            'points' => (object) $points,
        ]);
    }

    /**
     * Saves the cells the teacher changed. Only touched cells are sent.
     */
    public function saveScores(Request $request, Instrument $instrument, RecordScores $recordScores, UsageRecorder $usage): RedirectResponse
    {
        Gate::authorize('assess', $instrument->schoolClass);
        $this->ensureNotCancelled($instrument);

        $data = $request->validate([
            'cells' => ['required', 'array'],
            'cells.*.enrollment_id' => ['required', 'integer'],
            'cells.*.instrument_item_id' => ['required', 'integer'],
            'cells.*.result_state' => ['required', 'string'],
            'cells.*.lock_version' => ['required', 'integer', 'min:0'],
            // The sign and the ceiling depend on the question (only a deduction takes a negative
            // mark) and are checked by RecordScores. Here only what DECIMAL(8,4) can hold, so a
            // number the column cannot store is refused before it reaches the database.
            'cells.*.points_earned' => ['nullable', 'numeric', 'between:-9999.9999,9999.9999'],
            'cells.*.state_reason' => ['nullable', 'string', 'max:255'],
            // A grelha grava sozinha (0.195.0): o mesmo pedido, sem o toast de
            // sucesso — uma pausa de três segundos não é uma notícia. O aviso
            // de células obsoletas continua, porque esse muda o que está no ecrã.
            'autosave' => ['sometimes', 'boolean'],
        ]);

        // Guard the ids against the instrument itself, so a tampered payload
        // cannot write a score onto another class's student or item.
        $validItemIds = $instrument->items()->pluck('id')->all();
        $validEnrollmentIds = $instrument->schoolClass->enrollments()->pluck('id')->all();

        foreach ($data['cells'] as $index => $cell) {
            abort_unless(in_array($cell['instrument_item_id'], $validItemIds, true), 422);
            abort_unless(in_array($cell['enrollment_id'], $validEnrollmentIds, true), 422);

            // The «sem bónus atribuído» marker is born only in the assisted
            // completion. A cell coming back from the grid was touched by the
            // teacher, so it is theirs now: the marker is dropped (and can never
            // be forged from here).
            if (($cell['state_reason'] ?? null) === InstrumentCompleteness::BONUS_NOT_AWARDED) {
                $data['cells'][$index]['state_reason'] = null;
            }
        }

        try {
            $result = $recordScores->save($instrument, $data['cells'], $this->user());
        } catch (ScoreExceedsMaximumException $exception) {
            return back()->withErrors(['cells' => $exception->getMessage()]);
        } catch (CorrectionWorkflowException $exception) {
            // A closed correction refuses the write with a message rather than
            // a 500 — the teacher is told to reopen it.
            return back()->withErrors(['cells' => $exception->getMessage()]);
        } catch (EnrollmentNotAcceptingAssessmentsException $exception) {
            // A student who left: the whole batch is refused (E09).
            return back()->withErrors(['cells' => $exception->getMessage()]);
        }

        if ($result->changed > 0) {
            $usage->action(UsageEventType::ScoresRecorded, $instrument, $result->changed);
        }

        // Say so. Every other action on this page flashes — completing,
        // reopening, cancelling, reverting — and saving was the one that did
        // not, so a successful save looked exactly like a button that does
        // nothing: the «N alterações por guardar» counter simply vanished and
        // nothing took its place (§5).
        Inertia::flash('scoreSaveResult', [
            'written' => $result->written,
            'versions' => $result->versions,
            'stale' => $result->stale,
        ]);

        if ($result->stale === []) {
            if (! $request->boolean('autosave')) {
                Inertia::flash('toast', ['type' => 'success', 'message' => 'Alterações guardadas.']);
            }
        } else {
            $count = count($result->stale);
            Inertia::flash('toast', [
                'type' => 'warning',
                'message' => $count === 1
                    ? '1 alteração não foi guardada porque a grelha tinha sido alterada entretanto — o valor foi atualizado.'
                    : "{$count} alterações não foram guardadas porque a grelha tinha sido alterada entretanto — os valores foram atualizados.",
            ]);
        }

        return back();
    }

    /**
     * Saves the «Conteúdo» row of the grid: the content assessed by each
     * question, kept in instrument_items.label. It is pedagogical metadata, not
     * a classification, so it is allowed once the correction is concluded; only
     * a cancelled instrument refuses it.
     */
    public function updateItemLabels(Request $request, Instrument $instrument): RedirectResponse
    {
        Gate::authorize('assess', $instrument->schoolClass);
        $this->ensureNotCancelled($instrument);

        $data = $request->validate([
            'labels' => ['required', 'array', 'min:1'],
            'labels.*' => ['nullable', 'string', 'max:500'],
        ]);

        $items = $instrument->items()->get()->keyBy('id');

        foreach (array_keys($data['labels']) as $itemId) {
            abort_unless(is_int($itemId) || ctype_digit((string) $itemId), 422);
            abort_unless($items->has((int) $itemId), 422);
        }

        $changed = 0;

        DB::transaction(function () use ($data, $items, &$changed): void {
            foreach ($data['labels'] as $itemId => $value) {
                $label = trim((string) $value);
                $label = $label === '' ? null : $label;

                /** @var InstrumentItem $item */
                $item = $items->get((int) $itemId);

                if ($item->label === $label) {
                    continue;
                }

                $item->update(['label' => $label]);
                $changed++;
            }
        });

        if ($changed > 0) {
            $this->audit->record(
                'instrument.item_labels_updated',
                $instrument,
                $this->user(),
                "Conteúdo das perguntas de «{$instrument->title}» atualizado ({$changed}) — {$instrument->schoolClass->label}.",
                ['class_id' => $instrument->class_id, 'instrument_id' => $instrument->id, 'changed' => $changed],
            );
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Conteúdo das perguntas guardado.']);

        return back();
    }

    /**
     * O comentário de UMA questão, lido quando o professor o abre na grelha (a grelha só sabe
     * se existe). Quem vê a grelha vê o comentário, como antes: a mesma autorização (`view` na
     * turma) e nada mais. A questão tem de ser deste elemento; outra dá 404. É texto do
     * professor que não deve ficar em cache.
     */
    public function showItemNote(Instrument $instrument, string $item): JsonResponse
    {
        Gate::authorize('view', $instrument->schoolClass);

        $question = $instrument->items()->where('ulid', $item)->first();

        abort_if($question === null, 404);

        $note = $question->criterion_note;

        return response()
            ->json(['note' => $note === null || $note === '' ? null : $note])
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * Saves the teacher's private note on each question/criterion of the grid
     * (instrument_items.criterion_note). Pedagogical metadata, like the
     * «Conteúdo»: allowed once the correction is concluded, refused only when
     * the instrument is cancelled. An empty or whitespace-only text clears it.
     */
    public function updateItemNotes(UpdateInstrumentItemNotesRequest $request, Instrument $instrument): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        // A autorização (`assess`) e os limites (10 000 caracteres, cabe na coluna) estão no Form Request.
        $this->ensureNotCancelled($instrument);

        /** @var array{notes: array<int|string, string|null>} $data */
        $data = $request->validated();

        $items = $instrument->items()->get()->keyBy('id');

        foreach (array_keys($data['notes']) as $itemId) {
            abort_unless(is_int($itemId) || ctype_digit((string) $itemId), 422);
            abort_unless($items->has((int) $itemId), 422);
        }

        $changed = 0;

        DB::transaction(function () use ($data, $items, &$changed): void {
            foreach ($data['notes'] as $itemId => $value) {
                $note = trim((string) $value);
                $note = $note === '' ? null : $note;

                /** @var InstrumentItem $item */
                $item = $items->get((int) $itemId);

                if ($item->criterion_note === $note) {
                    continue;
                }

                $item->update(['criterion_note' => $note]);
                $changed++;
            }
        });

        if ($changed > 0) {
            $this->audit->record(
                'instrument.item_notes_updated',
                $instrument,
                $this->user(),
                "Comentários das perguntas de «{$instrument->title}» atualizados ({$changed}) — {$instrument->schoolClass->label}.",
                ['class_id' => $instrument->class_id, 'instrument_id' => $instrument->id, 'changed' => $changed],
            );
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Comentários das perguntas guardados.']);

        return back();
    }

    /**
     * Gives the questions of each section the domain they are missing. Only
     * questions without any allocation are touched, and no mark changes; the
     * official classification, Resultados and the class follow-up are
     * computed live and simply start seeing the questions (AssignGroupDomains).
     */
    public function assignDomains(Request $request, Instrument $instrument, AssignGroupDomains $assigner): RedirectResponse
    {
        Gate::authorize('assess', $instrument->schoolClass);
        $this->ensureNotCancelled($instrument);

        $data = $request->validate([
            'assignments' => ['required', 'array', 'min:1'],
            'assignments.*.group' => ['required', 'string', 'max:40'],
            'assignments.*.domain_id' => ['required', 'integer'],
            // R7: o impacto que o professor viu e confirmou.
            'impact_fingerprint' => ['nullable', 'string', 'size:64'],
        ]);

        $map = [];

        foreach ($data['assignments'] as $assignment) {
            $map[(string) $assignment['group']] = (int) $assignment['domain_id'];
        }

        try {
            $created = $assigner->assign($instrument, $map, requireImpactConfirmation: true, impactFingerprint: $data['impact_fingerprint'] ?? null);
        } catch (InstrumentImpactConfirmationRequired $exception) {
            return $this->impactConfirmationRequired($exception);
        }

        $change = $assigner->lastChange;

        // T4: como na edição — a estrutura antes e depois e quantos alunos
        // viram um resultado mudar. Sem nomes nem notas.
        $this->audit->record(
            'instrument.domains_assigned',
            $instrument,
            $this->user(),
            Str::limit($change !== null && $change['affected_enrollment_count'] > 0
                ? "{$created} pergunta(s) associada(s) a domínios em ".count($map)." grupo(s). Resultados de {$change['affected_enrollment_count']} aluno(s) alterados, com confirmação."
                : "{$created} pergunta(s) associada(s) a domínios em ".count($map).' grupo(s).', 250),
            [
                'questions' => $created,
                'groups' => count($map),
                ...($change === null ? [] : [
                    'structure_changed' => true,
                    'structure_before' => $change['structure_before'],
                    'structure_after' => $change['structure_after'],
                    'affected_enrollment_count' => $change['affected_enrollment_count'],
                    'changed_result_count' => $change['changed_result_count'],
                    'impact_fingerprint' => $change['impact_fingerprint'],
                ]),
            ],
        );

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => match (true) {
                $created === 0 => 'Nenhuma pergunta estava por associar — nada foi alterado.',
                $created === 1 => '1 pergunta associada ao seu domínio. Os resultados foram recalculados.',
                default => "{$created} perguntas associadas aos seus domínios. Os resultados foram recalculados.",
            },
        ]);

        return back();
    }

    public function destroy(Instrument $instrument): RedirectResponse
    {
        Gate::authorize('assess', $instrument->schoolClass);

        $classId = $instrument->class_id;
        $classLabel = $instrument->schoolClass->label;
        $title = $instrument->title;
        $instrumentId = $instrument->id;

        // Um elemento com resultados não se elimina: anula-se (deixa de contar e o histórico fica).
        if ($this->hasRecordedResults($instrument)) {
            Inertia::flash('toast', ['type' => 'error', 'message' => 'Este elemento já tem resultados registados e não pode ser eliminado. Pode anulá-lo: deixa de contar para a classificação e o histórico fica preservado.']);

            return back();
        }

        $instrument->delete();

        $this->audit->record(
            'instrument.deleted',
            $instrument,
            $this->user(),
            "Elemento de avaliação «{$title}» eliminado — {$classLabel}.",
            ['class_id' => $classId, 'instrument_id' => $instrumentId],
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Elemento de avaliação eliminado.']);

        return to_route('instruments.index');
    }

    /**
     * «Resultado registado» é qualquer linha em student_item_scores: uma célula por avaliar não
     * tem linha (RecordScores apaga-a), por isso nota, falta ou dispensa contam todas. Uma só
     * query exists(); comentários de alunos e decisões de aplicabilidade não contam.
     */
    private function hasRecordedResults(Instrument $instrument): bool
    {
        return StudentItemScore::where('instrument_id', $instrument->getKey())->exists();
    }

    /**
     * The "Outro" sentinel (0, never a real id) resolves into a real
     * InstrumentType here, created on the fly if the teacher hasn't used this
     * exact name before — organization-scoped, per InstrumentType's own
     * "mine or system" design (its docblock already anticipated "a teacher
     * can add their own"; there was just no UI for it until now). Reusing an
     * existing custom type by name (rather than creating a duplicate every
     * time) keeps the unique(organization_id, code) constraint happy and
     * avoids a growing pile of near-identical types for the same label.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    protected function resolveInstrumentType(array $attributes): array
    {
        if ((int) ($attributes['instrument_type_id'] ?? null) !== 0) {
            unset($attributes['custom_instrument_type_name']);

            return $attributes;
        }

        $name = trim((string) ($attributes['custom_instrument_type_name'] ?? ''));
        // Str::slug() transliterates accents (e.g. "Portfólio" -> "portfolio")
        // instead of just stripping anything non-ASCII, so two names that
        // only differ by accent still collapse to the same code — a bare
        // [^A-Z0-9] regex would instead turn every accented letter into its
        // own "_", scattering near-identical names across different codes.
        $code = Str::of($name)->slug('_')->upper()->substr(0, 32)->value();
        $organizationId = app(CurrentOrganization::class)->id();

        // organization_id is deliberately NOT mass-assigned (it isn't in
        // InstrumentType's own #[Fillable] list) — the model's own
        // creating() hook sets it from the resolved tenant instead, exactly
        // as it already does for every other custom-type creation path.
        $type = InstrumentType::where('organization_id', $organizationId)->where('code', $code)->first()
            ?? InstrumentType::create(['name' => $name, 'code' => $code, 'default_purpose' => 'summative', 'is_active' => true]);

        $attributes['instrument_type_id'] = $type->id;
        unset($attributes['custom_instrument_type_name']);

        return $attributes;
    }

    /** @return array<string, mixed> */
    protected function attributesForSubmission(InstrumentRequest $request, ?Instrument $instrument = null): array
    {
        $intent = $request->validated('submission_intent');
        $attributes = $request->safe()->except(['items', 'groups', 'quick', 'submission_intent', 'impact_fingerprint', 'shared_source']);
        $attributes['status'] = match (true) {
            $intent === 'prepare' && ($instrument === null || $instrument->status === InstrumentStatus::Draft) => InstrumentStatus::Prepared,
            $intent === 'save' && $instrument === null => InstrumentStatus::Draft,
            // Neither branch above matched, which only happens with a real
            // $instrument: a null one always takes one of them (intent is
            // only ever 'save' or 'prepare', per InstrumentRequest).
            default => $instrument->status,
        };

        return $this->resolveInstrumentType($attributes);
    }

    /**
     * Na edição, os domínios que o instrumento já usa mas a versão do perfil da
     * turma deixou de ter continuam escolhíveis nessa linha, ditos no contexto da
     * versão em que existiam — nunca um campo em branco.
     *
     * @return list<array{id: int, label: string, name: string, removed: true}>
     */
    protected function removedDomainOptions(Instrument $instrument): array
    {
        $context = $this->removedDomains->for(
            $instrument->schoolClass,
            $instrument->items->flatMap(fn (InstrumentItem $item) => $item->domainAllocations->pluck('domain_id')),
        );

        $options = [];

        foreach ($context as $domainId => $entry) {
            if ($entry['outside_calculation']) {
                $options[] = ['id' => $domainId, 'label' => $entry['label'], 'name' => $entry['name'], 'removed' => true];
            }
        }

        return $options;
    }

    /**
     * @param  list<array{id: int, label: string, name: string, removed: true}>  $removedDomains  só na edição de um instrumento
     * @return array<string, mixed>
     */
    protected function formOptions(SchoolClass $class, array $removedDomains = []): array
    {
        return [
            'periods' => AcademicPeriod::where('academic_year_id', $class->academic_year_id)
                ->orderBy('sequence')->get(['id', 'label', 'starts_on', 'ends_on'])
                ->map(fn (AcademicPeriod $period) => [
                    'id' => $period->id,
                    'label' => $period->label,
                    'starts_on' => $period->starts_on->toDateString(),
                    'ends_on' => $period->ends_on->toDateString(),
                ]),
            'types' => InstrumentType::where('is_active', true)->orderBy('name')->get(['id', 'name', 'default_purpose'])
                ->map(fn (InstrumentType $type) => ['id' => $type->id, 'label' => $type->name, 'default_purpose' => $type->default_purpose]),
            // The domains this class's active profile version assesses.
            'domains' => $this->builder->domainsFor($class)
                ->map(fn ($domain) => ['id' => $domain->id, 'label' => $domain->name])
                ->concat($removedDomains)
                ->values(),
        ];
    }

    /**
     * As fontes de «Importar de outro elemento»: os elementos das turmas da MESMA disciplina onde o
     * professor leciona sem ser observador (importableSourcesQuery). São os elementos dessas turmas,
     * não só os que o próprio criou: um coprofessor (substituto) vê também os do titular, como
     * decidido na DR-4 (opção C). Quem só observa uma turma lê a grelha e os critérios, mas essa
     * turma não é fonte. Os elementos que um colega partilhou de propósito chegam por outro lado
     * (sharedInstrumentsFor, «Partilhados comigo»).
     *
     * Same subject does NOT by itself guarantee domain compatibility: two classes can share a
     * subject_id while assessing different domains (different grade levels or academic years under
     * separate profile versions), so domain allocations are additionally filtered to $class's own
     * valid domain set (InstrumentBuilder::domainsFor()) — an allocation for a domain the
     * destination class doesn't track is dropped rather than copied.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function importableInstrumentsFor(SchoolClass $class): array
    {
        $validDomainIds = $this->builder->domainsFor($class)->pluck('id')->all();

        $sources = $this->importableSourcesQuery($class)
            ->with(['schoolClass', ...$this->importSourceRelations()])
            ->orderByDesc('applied_on')
            ->get();

        return array_map(fn (Instrument $source) => [
            ...$this->presentImportSource($source, $validDomainIds),
            'class_label' => $source->schoolClass->label,
        ], $sources->all());
    }

    /**
     * «Partilhados comigo»: os elementos que colegas da escola partilharam com o professor
     * (MaterialShare ativa, elemento ainda existente), na MESMA forma das fontes próprias — só a
     * estrutura, com as alocações filtradas pelos domínios desta turma. Não leva a turma do
     * colega: leva a disciplina e quem partilhou. Vazio numa conta pessoal e numa sessão de
     * suporte, que não copia.
     *
     * @param  list<string>  $ownUlids  os elementos que já estão nas fontes próprias
     * @return array<int, array<string, mixed>>
     */
    protected function sharedInstrumentsFor(Request $request, SchoolClass $class, array $ownUlids): array
    {
        if ($request->session()->has('impersonator_id')) {
            return [];
        }

        $school = app(CurrentOrganization::class)->get()->isPersonal() ? [] : $this->schoolSharedInstrumentsFor($class, $ownUlids);

        return [...$school, ...$this->accountSharedInstrumentsFor($class)];
    }

    /**
     * Os partilhados por colegas da MESMA escola (MaterialShare), na versão atual do elemento.
     *
     * @param  list<string>  $ownUlids
     * @return array<int, array<string, mixed>>
     */
    private function schoolSharedInstrumentsFor(SchoolClass $class, array $ownUlids): array
    {

        $validDomainIds = $this->builder->domainsFor($class)->pluck('id')->all();

        $shares = $this->sharing->receivedQuery($this->user())
            ->with([
                'sharedBy:id,name',
                'instrument' => fn ($query) => $query->with(['schoolClass.subject', ...$this->importSourceRelations()]),
            ])
            ->orderByDesc('updated_at')
            ->limit(InstrumentSharing::RECEIVED_LIMIT)
            ->get();

        $shared = [];

        foreach ($shares as $share) {
            $source = $share->instrument;

            if ($source === null || in_array($source->ulid, $ownUlids, true)) {
                continue;
            }

            $shared[] = [
                // Os grupos só se copiam de um elemento da mesma disciplina.
                ...$this->presentImportSource($source, $validDomainIds, $source->schoolClass->subject_id === $class->subject_id),
                'share_ulid' => $share->ulid,
                'shared_by_name' => (string) $share->sharedBy?->name,
                'subject_label' => $source->schoolClass->subject?->name,
            ];
        }

        return $shared;
    }

    /**
     * Os partilhados por OUTROS UTILIZADORES do Lapispro, de qualquer escola (CrossAccountShare
     * aceite): a FOTOGRAFIA do envio, na mesma forma das outras fontes, com os domínios
     * correspondidos aos desta turma por código e nome; os que não correspondem vêm em
     * `unmatched_domains`. Nenhuma leitura da organização de quem enviou. Vazio com a chave
     * desligada.
     *
     * @return array<int, array<string, mixed>>
     */
    private function accountSharedInstrumentsFor(SchoolClass $class): array
    {
        if (! app(MaterialSharing::class)->participates($this->user())) {
            return [];
        }

        $shares = app(CrossAccountShares::class)->acceptedFor($this->user())
            ->with('sender:id,name')
            ->orderByDesc('responded_at')
            ->limit(InstrumentSharing::RECEIVED_LIMIT)
            ->get();

        if ($shares->isEmpty()) {
            return [];
        }

        $domains = $this->builder->domainsFor($class);
        $presenter = app(CrossAccountSharePresenter::class);

        return $shares->map(fn (CrossAccountShare $share): ?array => $presenter->forImport($share, $domains))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $shared
     */
    private function preselectedShare(Request $request, array $shared): ?string
    {
        $requested = $request->query('partilha');

        return is_string($requested) && in_array($requested, array_column($shared, 'share_ulid'), true) ? $requested : null;
    }

    /**
     * Na renderização normal só vai a contagem (`sharingSummary`); a lista de colegas e de
     * partilhas (`sharing`) só se lê quando o diálogo a pede (`only: ['sharing']`).
     *
     * @return array<string, mixed>
     */
    private function sharingProp(Instrument $instrument): array
    {
        $user = $this->user();
        $organization = app(CurrentOrganization::class)->get();
        $impersonating = request()->session()->has('impersonator_id');
        $summary = $this->sharing->summaryFor($user, $instrument, $organization, $impersonating);

        return [
            ...($summary === null ? [] : [
                'sharingSummary' => $summary,
                'sharing' => Inertia::optional(fn () => $this->sharing->panelFor($user, $instrument, $organization, $impersonating)),
            ]),
            ...$this->accountSharingProp($instrument),
        ];
    }

    /**
     * «Com outro utilizador do Lapispro»: as chaves só existem com a chave ligada, com
     * `collaboration_initiate` e competência para partilhar a estrutura — senão a página fica como
     * era. Na renderização normal vai só a contagem; a lista das partilhas deste elemento lê-se ao
     * abrir o diálogo (`only: ['accountSharing']`).
     *
     * @return array<string, mixed>
     */
    private function accountSharingProp(Instrument $instrument): array
    {
        $user = $this->user();

        if (! app(MaterialSharing::class)->mayInitiate($user) || ! Gate::allows('shareStructure', $instrument->schoolClass)) {
            return [];
        }

        $shares = app(CrossAccountShares::class);
        $presenter = app(CrossAccountSharePresenter::class);

        return [
            // `invites_without_account` só existe com os convites a quem não tem conta ligados: sem a
            // data, a página fica byte a byte como era.
            'accountSharingSummary' => ['count' => $shares->sentOf($user, $instrument)->count()]
                + (MaterialSharing::invitationsEnabled() ? ['invites_without_account' => true] : []),
            'accountSharing' => Inertia::optional(fn (): array => [
                'shares' => $shares->sentOf($user, $instrument)
                    ->with('recipient:id,name')
                    ->orderBy('created_at')
                    ->get()
                    ->map(fn (CrossAccountShare $share): array => $presenter->forSenderList($share))
                    ->values()
                    ->all(),
                'message_max' => MaterialSharing::limits()['message_max'],
            ]),
        ];
    }

    /**
     * As relações que uma fonte de importação carrega. Só as colunas que a lista usa: o texto das
     * notas (até 10 000 caracteres por questão, em todas as fontes) nem sai da base de dados —
     * basta saber se existe. Uma coluna nova que a lista precise de mostrar tem de entrar aqui.
     *
     * @return array<string, mixed>
     */
    private function importSourceRelations(): array
    {
        return [
            'items' => fn ($query) => $query
                ->select(['id', 'instrument_id', 'instrument_group_id', 'ulid', 'code', 'label', 'points_possible', 'is_bonus', 'sequence'])
                ->selectRaw("CASE WHEN criterion_note IS NOT NULL AND criterion_note <> '' THEN 1 ELSE 0 END AS has_criterion_note"),
            'items.domainAllocations' => fn ($query) => $query,
            'groups' => fn ($query) => $query->select(['id', 'instrument_id', 'label', 'sequence']),
        ];
    }

    /**
     * A estrutura de uma fonte de importação, e nada mais: nunca alunos, pontuações, comentários
     * nem resultados.
     *
     * Com `$withGroups` (uma fonte da MESMA disciplina da turma de destino) vão também os grupos —
     * nome e ordem — e, em cada questão, o `group_index` que a põe no seu grupo, como na edição.
     * Copiar um elemento com grupos deixava de os ter: todas as questões caíam num só grupo sem nome.
     * Os grupos chegam ao formulário como grupos novos; não levam identificador da fonte.
     *
     * @param  array<mixed>  $validDomainIds  os ids dos domínios da turma de destino (InstrumentBuilder::domainsFor)
     * @return array<string, mixed>
     */
    private function presentImportSource(Instrument $source, array $validDomainIds, bool $withGroups = true): array
    {
        $groups = $source->groups->values();
        $groupIndexById = $groups->mapWithKeys(
            fn (InstrumentGroup $group, int $index) => [$group->id => $index],
        )->all();

        return [
            'ulid' => $source->ulid,
            'title' => $source->title,
            'applied_on' => $source->applied_on->toDateString(),
            'total_points' => $source->total_points === null ? null : (float) $source->total_points,
            'allow_bonus' => $source->allow_bonus,
            ...($withGroups ? ['groups' => $groups->map(fn (InstrumentGroup $group) => ['label' => $group->label])->all()] : []),
            'items' => array_map(fn (InstrumentItem $item) => [
                ...($withGroups ? ['group_index' => $groupIndexById[$item->instrument_group_id] ?? 0] : []),
                // A nota da questão não vai aqui: com até 10 000 caracteres por questão e todas as
                // fontes da disciplina, de todos os anos, a página de criar chegava a vários
                // megabytes. Vai só a indicação de que existe; o texto lê-se ao importar
                // (importableSourceNotes / sharedSourceNotes), ligado à questão pela ulid — nunca pela posição.
                'ulid' => $item->ulid,
                'code' => $item->code,
                'label' => $item->label,
                'has_criterion_note' => (int) $item->getAttribute('has_criterion_note') === 1,
                'points_possible' => $item->points_possible === null ? null : (float) $item->points_possible,
                'is_bonus' => $item->is_bonus,
                'domains' => array_values(array_filter(array_map(
                    fn ($allocation) => in_array($allocation->domain_id, $validDomainIds, true) ? [
                        'domain_id' => $allocation->domain_id,
                        'allocation_percent' => (float) $allocation->allocation_percent,
                    ] : null,
                    $item->domainAllocations->all(),
                ))),
            ], $source->items->all()),
        ];
    }

    /**
     * Os elementos que a página de criar oferece para importar: os das turmas da MESMA disciplina
     * onde o professor leciona sem ser observador. Uma só definição para a lista e para a leitura das notas, para que a
     * leitura nunca aceite uma fonte que a lista não ofereceria.
     *
     * @return Builder<Instrument>
     */
    protected function importableSourcesQuery(SchoolClass $class): Builder
    {
        // DR-4, opção C (DEC-RESP-20261224-C): quem só observa uma turma consulta a grelha e os
        // critérios, mas não copia os critérios de correção nem a estrutura elaborados por outro
        // professor. Só são fontes as turmas onde o utilizador leciona.
        return Instrument::query()
            ->whereHas('schoolClass.teachers', fn ($query) => $query
                ->whereKey($this->user()->getKey())
                ->where('class_teachers.role', '!=', 'observer'))
            ->whereHas('schoolClass', fn ($query) => $query->where('subject_id', $class->subject_id));
    }

    /**
     * As notas das questões de UMA fonte de importação, lidas só quando o professor importa.
     *
     * A autorização é a da página de criar (assess na turma de destino) e a fonte tem de ser uma das
     * que essa página oferece: outra disciplina, a turma de um colega ou outra organização dão 404,
     * sem distinguir «não existe» de «não é tua». Só saem as notas não vazias, por ulid da questão.
     * É texto do professor que não deve ficar em cache, como o comentário lido a pedido (F1-B).
     */
    public function importableSourceNotes(SchoolClass $class, string $instrument): JsonResponse
    {
        Gate::authorize('assess', $class);

        $source = $this->importableSourcesQuery($class)
            ->where('ulid', $instrument)
            ->with('items')
            ->first();

        abort_if($source === null, 404);

        return $this->criterionNotesResponse($source);
    }

    /**
     * As notas das questões de um elemento PARTILHADO por um colega, lidas ao copiar. Pela ulid da
     * partilha: só quem a recebeu, só enquanto está ativa, e só com `assess` na turma de destino.
     * Uma partilha retirada, de outra pessoa ou de outra organização dá 404, sem distinguir. Uma
     * sessão de suporte não copia.
     */
    public function sharedSourceNotes(Request $request, SchoolClass $class, string $share): JsonResponse
    {
        Gate::authorize('assess', $class);
        $this->refuseDuringImpersonation($request);

        $record = $this->sharing->receivedShare($this->user(), $share);
        $source = $record?->instrument()->with('items')->first();

        abort_if($source === null, 404);

        return $this->criterionNotesResponse($source);
    }

    /**
     * As notas de critério da FOTOGRAFIA de um elemento partilhado por outro utilizador do
     * Lapispro, lidas ao copiar: só quem a aceitou, enquanto está na sua lista, e só com `assess` na
     * turma de destino. Qualquer outro caso dá 404, sem distinguir. Nada da organização de quem
     * enviou é lido.
     */
    public function accountSharedSourceNotes(Request $request, SchoolClass $class, string $share): JsonResponse
    {
        Gate::authorize('assess', $class);
        $this->refuseDuringImpersonation($request);

        $record = app(CrossAccountShares::class)->acceptedFor($this->user())->where('ulid', $share)->first();

        abort_if($record === null, 404);

        return response()->json(['notes' => (object) app(CrossAccountSharePresenter::class)->notes($record)])
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * Só as notas não vazias, por ulid da questão. É texto do professor que não deve ficar em
     * cache, como o comentário lido a pedido (F1-B).
     */
    private function criterionNotesResponse(Instrument $source): JsonResponse
    {
        $notes = [];

        foreach ($source->items as $item) {
            if ($item->criterion_note !== null && $item->criterion_note !== '') {
                $notes[$item->ulid] = $item->criterion_note;
            }
        }

        return response()
            ->json(['notes' => (object) $notes])
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * «N alunos desta turma têm adaptações à avaliação» (ElementAdaptations): uma leitura
     * derivada das medidas abertas, à data do elemento, para quem pode VER a turma — os
     * observadores incluídos. Só com a ligação da folha de preparação a mais.
     *
     * A chave só existe quando há algo a mostrar — nas turmas sem adaptações, ou sem o módulo
     * Estratégias e Medidas, a página fica exatamente como era. Nunca vai para a grelha
     * imprimível, as exportações, a Pauta nem contextos de IA.
     *
     * @param  array{payload: array<string, mixed>, markers: array<int, mixed>}|null  $reading
     * @return array<string, array<string, mixed>>
     */
    protected function assessmentAdaptationsProp(Instrument $instrument, ?array $reading): array
    {
        return $reading === null ? [] : ['assessmentAdaptations' => [
            ...$reading['payload'],
            'sheet_href' => route('instruments.preparation-sheet', $instrument->ulid),
        ]];
    }

    /**
     * A cancelled instrument is read-only — no editing, no score entry — until
     * "Reverter anulação" (Task 4) brings it back. Shared by edit(), update(),
     * and saveScores().
     */
    /**
     * R7: nada foi escrito. O ecrã mostra quem e o que muda (e, se os dados
     * mudaram desde o impacto mostrado, di-lo); voltar a enviar com esta
     * impressão digital aplica exatamente isso.
     */
    protected function impactConfirmationRequired(InstrumentImpactConfirmationRequired $exception): RedirectResponse
    {
        Inertia::flash('structureImpact', [
            ...$exception->impact,
            'changed_since_shown' => $exception->changedSinceShown,
            'notice' => $exception->getMessage(),
        ]);

        return back()->withErrors(['impact' => $exception->getMessage()]);
    }

    protected function ensureNotCancelled(Instrument $instrument): void
    {
        abort_if(
            $instrument->status === InstrumentStatus::Cancelled,
            403,
            'Este elemento de avaliação está anulado — reverta a anulação antes de o editar ou lançar notas.',
        );
    }

    protected function user(): User
    {
        /** @var User $user */
        $user = request()->user();

        return $user;
    }

    /**
     * Conteúdos (ou aprendizagens) já usados, para sugerir ao professor — P8.1, D1.
     *
     * Âmbito: os elementos desta turma (a mesma que a autorização da página já exige) e os das OUTRAS
     * turmas da MESMA disciplina onde o utilizador leciona (não as que só observa), na organização
     * corrente (escopo global). É o âmbito das fontes de importação (DR-4 C): o que se oferece para
     * copiar é o que se oferece para sugerir. Só texto
     * de conteúdo; nenhum dado de alunos. Deduplicado sem distinguir maiúsculas, do mais recente
     * para o mais antigo, no máximo 50. Um rótulo igual ao código («Item 1», de uma importação) não
     * é conteúdo.
     *
     * @return list<string>
     */
    private function contentSuggestions(SchoolClass $class): array
    {
        // As turmas primeiro (poucas), e só depois as questões dos seus elementos.
        $classIds = SchoolClass::query()
            ->where('subject_id', $class->subject_id)
            ->writtenBy($this->user())->inSchool()
            ->pluck('id')
            ->push($class->getKey())
            ->unique()
            ->values()
            ->all();

        $labels = InstrumentItem::query()
            ->whereHas('instrument', fn ($query) => $query->whereIn('class_id', $classIds))
            ->whereNotNull('label')
            ->whereColumn('label', '!=', 'code')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(500)
            ->pluck('label');

        $suggestions = [];

        foreach ($labels as $label) {
            $label = trim((string) $label);
            $key = mb_strtolower($label);

            if ($label === '' || isset($suggestions[$key])) {
                continue;
            }

            $suggestions[$key] = $label;

            if (count($suggestions) >= 50) {
                break;
            }
        }

        return array_values($suggestions);
    }
}
