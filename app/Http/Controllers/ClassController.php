<?php

namespace App\Http\Controllers;

use App\Actions\Classes\ArchiveSchoolClass;
use App\Actions\Classes\GuardProfileAssociation;
use App\Http\Requests\ClassRequest;
use App\Models\AcademicYear;
use App\Models\AcademicYearStatus;
use App\Models\Accompaniment;
use App\Models\AssessmentProfile;
use App\Models\AssessmentProfileVersion;
use App\Models\ClassGroup;
use App\Models\Classification;
use App\Models\ClassNotebookEntry;
use App\Models\ClassStatus;
use App\Models\Enrollment;
use App\Models\ExternalSubjectResult;
use App\Models\RecurringLessonSlot;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\SubjectParticipation;
use App\Models\SubjectParticipationReason;
use App\Models\User;
use App\Rules\BelongsToCurrentOrganization;
use App\Services\Assessment\ClassCohort;
use App\Services\Assessment\ReassociateClassDomains;
use App\Services\Audit\AuditLog;
use App\Services\Classes\ClassOthersWork;
use App\Services\Classes\ClassProfileUpdateOffer;
use App\Services\Classes\ClassRightNow;
use App\Services\Classes\ClassRoster;
use App\Services\Classes\ClassSubstitutions;
use App\Services\Classes\ReusableStudents;
use App\Services\Classes\SchoolClassHistory;
use App\Services\ClassService;
use App\Services\EnrollmentHistory;
use App\Services\Enrollments\FormerStudentsPayload;
use App\Services\Students\PossibleStudents;
use App\Services\Timetable\DefaultValidity;
use App\Support\Assessment\GradeLevelLabel;
use App\Support\Entitlements\Entitlements;
use App\Support\Help\HelpArticle;
use App\Support\Help\HelpCenter;
use App\Support\Retention\ResolveSelectedAcademicYear;
use App\Support\SupportSessions\ReservedAreas;
use App\Support\Tenancy\CurrentOrganization;
use App\Support\Usage\UsageEventType;
use App\Support\Usage\UsageRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ClassController extends Controller
{
    public function __construct(
        protected ClassService $service,
        protected Entitlements $entitlements,
        protected CurrentOrganization $currentOrganization,
        protected ArchiveSchoolClass $archiveSchoolClass,
        protected AuditLog $audit,
        protected ClassProfileUpdateOffer $profileUpdateOffer,
    ) {}

    public function index(Request $request, ResolveSelectedAcademicYear $resolveYear, ClassSubstitutions $substitutions): Response
    {
        Gate::authorize('viewAny', SchoolClass::class);

        // O ano letivo escolhido no chip é o contexto da lista (E11): por
        // omissão só as turmas desse ano; `?ano=todos` mostra-as todas. Sem
        // ano resolvido (organização nova) não há nada a filtrar.
        $selectedYear = $resolveYear->for(
            AcademicYear::query()->forSchool()->orderByDesc('starts_on')->get(),
            is_int($sessionYearId = $request->session()->get('academic_year_id')) ? $sessionYearId : null,
        );
        $showAllYears = $selectedYear === null || $request->query('ano') === 'todos';

        // Only the teacher's own classes (§23). Tenant isolation plus class_teachers.
        // Arquivadas ficam de fora por omissão — têm a sua própria lista, em
        // classes.archived, que continua a abranger todos os anos.
        $otherYearsCount = $showAllYears
            ? 0
            : $this->teacherClasses()->notArchived()->where('academic_year_id', '!=', $selectedYear->getKey())->count();

        $writable = $this->writableClassIds();
        $substituting = $substitutions->substitutedBy($this->user());

        $classes = $this->teacherClasses()
            ->notArchived()
            ->when(! $showAllYears, fn (Builder $query) => $query->where('academic_year_id', $selectedYear->getKey()))
            ->with(['subject', 'academicYear'])
            ->withCount('enrollments')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (SchoolClass $class) => [
                'ulid' => $class->ulid,
                'label' => $class->label,
                'subject' => $class->subject->name,
                'academic_year' => $class->academicYear->label,
                'grade_level' => $class->grade_level,
                'status_label' => $class->status->label(),
                'status' => $class->status->value,
                'students_count' => $class->enrollments_count,
                // Quem só observa a turma não a edita: o cartão não oferece o lápis.
                'can_update' => in_array($class->id, $writable, true),
                // Só para quem a leciona em substituição: até quando, se houver data.
                'substitution' => $substituting[$class->id] ?? null,
            ]);

        return Inertia::render('classes/Index', [
            'classes' => $classes,
            'viewingArchived' => false,
            'yearFilter' => [
                'label' => $selectedYear?->label,
                'showingAll' => $showAllYears,
                'otherYearsCount' => $otherYearsCount,
            ],
            // «Configurar horários» só existe com o módulo das aulas.
            'canConfigureSchedules' => $this->entitlements->allows('lessons'),
        ]);
    }

    /**
     * «Turmas arquivadas» — a mesma lista, ao contrário, com a informação de
     * retenção que a turma ativa não precisa de mostrar.
     */
    /** @return list<int> as turmas onde o utilizador altera dados (nunca as que só observa) */
    private function writableClassIds(): array
    {
        return array_values(array_map('intval', SchoolClass::query()->inSchool()->writtenBy($this->user())->pluck('id')->all()));
    }

    public function archived(): Response
    {
        Gate::authorize('viewAny', SchoolClass::class);

        $writable = $this->writableClassIds();

        $classes = $this->teacherClasses()
            ->archivedOnly()
            ->with(['subject', 'academicYear'])
            ->withCount('enrollments')
            ->orderByDesc('archived_at')
            ->get()
            ->map(fn (SchoolClass $class) => [
                'ulid' => $class->ulid,
                'label' => $class->label,
                'subject' => $class->subject->name,
                'academic_year' => $class->academicYear->label,
                'grade_level' => $class->grade_level,
                'status_label' => $class->status->label(),
                'status' => $class->status->value,
                'students_count' => $class->enrollments_count,
                // Reativar é de quem escreve na turma (SchoolClassPolicy::restore).
                'can_update' => in_array($class->id, $writable, true),
                'archived_at' => $class->archived_at?->toDateString(),
                'eligible_for_deletion_at' => $class->eligibleForPermanentDeletionAt()?->toDateString(),
                'is_eligible_for_deletion' => $class->isEligibleForPermanentDeletion(),
            ]);

        return Inertia::render('classes/Index', ['classes' => $classes, 'viewingArchived' => true]);
    }

    /**
     * "Configurar horários" — the front door onto both ways a teacher fills in
     * a turma's schedule: importing a PDF (timetable-imports.create, unchanged)
     * or configuring one turma at a time by hand on its own page
     * (LessonScheduleEditor, unchanged). This picker creates nothing itself —
     * it only points at the two existing flows.
     */
    public function scheduleSetup(): Response
    {
        Gate::authorize('viewAny', SchoolClass::class);

        // Como «Configurar manualmente» no Horário do Professor: configuração
        // operacional atual, logo só turmas não arquivadas. Nada é apagado.
        $classes = $this->teacherClasses()
            ->notArchived()
            ->with('subject')
            ->orderBy('label')
            ->get()
            ->map(fn (SchoolClass $class) => [
                'ulid' => $class->ulid,
                'label' => $class->label,
                'subject' => $class->subject->name,
            ])
            ->values();

        return Inertia::render('classes/ScheduleSetup', ['classes' => $classes]);
    }

    public function create(HelpCenter $helpCenter): Response
    {
        Gate::authorize('create', SchoolClass::class);

        $options = $this->formOptions();
        // Uma turma nova não nasce num ano encerrado ou arquivado (AcademicYearAcceptsNewClasses):
        // o seletor da criação só oferece os anos abertos. Fica aqui, e não em formOptions().
        $openStatuses = array_values(array_filter(AcademicYearStatus::cases(), fn (AcademicYearStatus $status) => $status->isEditable()));
        $openYearIds = AcademicYear::query()->whereIn('status', $openStatuses)->pluck('id');
        $allYears = $options['academicYears'];
        $options['academicYears'] = $allYears->whereIn('id', $openYearIds)->values();

        return Inertia::render('classes/Create', [
            ...$options,
            // Há anos, mas todos fechados: a página diz isso, e não «ainda não existe nenhum ano».
            'hasClosedYears' => $allYears->count() > $options['academicYears']->count(),
            'helpArticles' => $this->helpArticles($helpCenter, 'classes.create'),
        ]);
    }

    /**
     * «Precisa de ajuda?» — the articles that declare this route as context.
     *
     * @return list<array<string, mixed>>
     */
    protected function helpArticles(HelpCenter $helpCenter, string $routeName): array
    {
        return array_values($helpCenter->forContext($routeName)
            ->map(fn (HelpArticle $article): array => $article->toArray())
            ->all());
    }

    public function store(ClassRequest $request, UsageRecorder $usage): RedirectResponse
    {
        Gate::authorize('create', SchoolClass::class);

        $class = $this->service->create(
            [...$request->safe()->only(['label', 'academic_year_id', 'subject_id', 'grade_level', 'assessment_profile_version_id']), 'is_support_class' => $request->boolean('is_support_class'), 'status' => 'preparation'],
            $this->user(),
        );

        $this->audit->record(
            'class.created',
            $class,
            $this->user(),
            "Turma {$class->label} criada.",
            ['class_id' => $class->id],
        );

        $usage->action(UsageEventType::ClassCreated, $class);

        return to_route('classes.show', $class->ulid);
    }

    public function show(SchoolClass $class, EnrollmentHistory $history, ClassRoster $roster, SchoolClassHistory $classHistory, ReusableStudents $reusableStudents, HelpCenter $helpCenter): Response
    {
        Gate::authorize('view', $class);

        $class->load(['subject', 'academicYear', 'profileVersion.profile', 'profileVersion.scale']);

        $timezone = $this->currentOrganization->get()->timezone;
        $today = CarbonImmutable::now($timezone)->toDateString();

        $enrollmentsWithHistory = $history->idsWithHistoryIn($class);

        // E13, D7: quais alunos desta turma têm hoje um acompanhamento — só com a área e só
        // acompanhamentos VIGENTES (os terminados não se mostram à turma), numa consulta,
        // seja qual for o tamanho da turma. `null` sem a área: a página não muda.
        // Numa sessão de suporte, a marca «acompanhado» não se mostra (área reservada).
        $accompaniedStudents = $this->entitlements->allows('accompaniment') && ReservedAreas::canRead(ReservedAreas::ACCOMPANIMENT)
            ? Accompaniment::query()->current()
                ->whereIn('student_id', $class->activeEnrollments()->select('student_id'))
                ->pluck('student_id')->flip()
            : null;
        // O que só sai com confirmação do professor (os comentários): uma
        // query fixa para a turma inteira, nunca uma por aluno.
        $discardsByEnrollment = $history->labelsNeedingConfirmationIn($class);

        // Os grupos e a sua composição DE HOJE, em duas consultas para a turma
        // inteira — nunca uma por grupo nem uma por aluno (§ ClassRoster).
        // `withCount('memberships')` daria o número errado de propósito: contaria
        // também as janelas já fechadas, e «T1 (14)» num grupo de oito alunos é
        // pior do que nenhum número.
        $hasLessonsModule = $this->entitlements->allows('lessons');
        $classGroups = $hasLessonsModule ? $class->classGroups()->get() : collect();
        // «Hoje», mas dentro do ano letivo desta turma: em setembro, antes de o
        // ano abrir, «quem está em T1» só pode querer dizer «quem vai estar»
        // (§ ClassRoster::readingDateFor()). Sem isto o ecrã dizia «0 alunos»
        // logo a seguir a o professor os ter distribuído.
        $rosterDate = $hasLessonsModule ? $roster->readingDateFor($class, $today) : $today;
        $composition = $hasLessonsModule
            ? $roster->compositionFor(
                $class,
                array_values(array_map(intval(...), $class->activeEnrollments()->pluck('id')->all())),
                $rosterDate,
            )
            : ['groups' => [], 'counts' => [], 'since' => []];
        $memberCounts = $composition['counts'];
        $groupByEnrollment = $composition['groups'];
        $groupSince = $composition['since'];
        $groupLabelsById = $classGroups->pluck('label', 'id');

        $origins = $class->is_support_class
            ? $reusableStudents->originsFor(
                $class,
                $this->user(),
                array_values(array_map(intval(...), $class->activeEnrollments()->pluck('student_id')->all())),
            )
            : [];

        // «Trazer alunos de uma turma anterior»: só numa turma normal, sem alunos e onde
        // o professor pode inscrever. Calculado só nesse caso — nunca numa turma já com
        // alunos nem numa turma de apoio.
        $previousClasses = ! $class->is_support_class
            && ! $class->isArchived()
            && ! $class->activeEnrollments()->exists()
            && Gate::allows('manageRoster', $class)
                ? $reusableStudents->previousClasses($class, $this->user())
                : [];

        // Quem frequenta a disciplina HOJE, e quem não frequenta — o mesmo
        // resolver único que a análise de resultados já usa (ClassCohort),
        // para que esta secção nunca discorde da estatística sobre o que é
        // «frequentar». `RÓTULA`, não filtra: continua a mostrar todos os
        // alunos da turma no ecrã, só que com o estado dito por palavras.
        $cohort = ClassCohort::for($class, $today);

        // O resultado externo mais recente de cada inscrição — um por
        // inscrição chega a este ecrã (o ano completo, quando existe, ou o
        // último período lançado); editar um período específico faz-se
        // corrigindo o mesmo registo, tal como RecordExternalSubjectResult
        // já trata «já existe uma linha para este período» como correção.
        $externalResultsByEnrollment = ExternalSubjectResult::query()
            ->whereIn('enrollment_id', $class->enrollments()->select('id'))
            ->orderByDesc('recorded_on')
            ->get()
            ->groupBy('enrollment_id')
            ->map(fn ($results) => $results->first());

        // Quem pode abrir/fechar uma janela de não-frequência ou lançar um
        // resultado externo — ensinar a turma, e não ser observer (§
        // SubjectParticipationPolicy::manage()). Calculado uma vez para o
        // ecrã inteiro, e não em cada botão, porque a resposta é a mesma
        // para todos.
        $canDelete = Gate::allows('delete', $class);
        $canManageParticipation = Gate::allows('manage', [SubjectParticipation::class, $class]);
        $canGrantEnrollmentExceptions = Gate::allows('grantEnrollmentExceptions', $class);
        $formerStudents = app(FormerStudentsPayload::class);
        $canSeeExceptionHistory = Gate::allows('viewEnrollmentExceptions', $class) || Gate::allows('hasWriteRole', $class);

        return Inertia::render('classes/Show', [
            'schoolClass' => [
                'ulid' => $class->ulid,
                'id' => $class->id,
                'label' => $class->label,
                'is_support_class' => $class->is_support_class,
                'subject' => $class->subject->name,
                'academic_year' => $class->academicYear->label,
                'grade_level' => $class->grade_level,
                'status' => $class->status->value,
                'status_label' => $class->status->label(),
                'profile_name' => $class->profileVersion?->profile?->name,
                'profile' => $this->profileSummary($class),
                // B3: o perfil que a ficha mostra — volta no pedido de associação.
                'profile_version_ulid' => $class->profileVersion?->ulid,
                'profile_update' => $this->profileUpdateOffer($class),
                // Só o titular aplica uma versão nova (9.5): a página diz quando há uma
                // por rever que quem olha não pode aplicar, e esconde o resto.
                'profile_update_blocked' => $this->profileUpdateOffer->blockedFor($class),
                'can_apply_profile' => Gate::allows('applyProfileVersion', $class),
                // Só para quem pode aplicar o perfil: quantos domínios fora do cálculo do período os
                // elementos da turma ainda usam — a ligação para os associar de uma só vez (9.6).
                'domains_outside_count' => Gate::allows('applyProfileVersion', $class) ? app(ReassociateClassDomains::class)->outsideCount($class) : 0,
                'subject_id' => $class->subject_id,
                'archived' => $class->isArchived(),
                'archived_at' => $class->archived_at?->toDateString(),
                'eligible_for_deletion_at' => $class->eligibleForPermanentDeletionAt()?->toDateString(),
                // Só quem pode eliminar (o titular) vê o botão (E11): a regra de
                // negócio — arquivada, retenção cumprida, sem história — decide
                // se a turma é elegível; `delete` decide a quem se mostra.
                'is_eligible_for_deletion' => $canDelete && $class->isEligibleForPermanentDeletion(),
                // O facto, sem a permissão: a nota «Elegível para eliminação
                // definitiva» informa qualquer professor da turma.
                'retention_elapsed' => $class->isEligibleForPermanentDeletion(),
                // «Eliminar definitivamente» já, sem arquivar: só uma turma em
                // preparação sem história. Apresentação — ClassController::destroy
                // volta a perguntar.
                'can_delete_in_preparation' => $canDelete
                    && ! $class->isArchived()
                    && $class->status === ClassStatus::Preparation
                    && $classHistory->blockingInPreparation($class) === [],
            ],
            // Só no ano letivo escolhido na barra superior: é nele que as Aulas abrem.
            'rightNow' => app(ClassRightNow::class)->for(
                $class,
                $this->user(),
                app(ResolveSelectedAcademicYear::class)->forRequest(AcademicYear::query()->forSchool()->get(), request()),
            ),
            'shortcuts' => $this->shortcuts($class),
            'othersWork' => $this->othersWorkEntry($class),
            'helpArticles' => $this->helpArticles($helpCenter, 'classes.show'),
            // Para a mensagem «sem perfis disponíveis»: há perfis desta disciplina
            // ainda em preparação, e quem olha pode geri-los?
            'profilesInPreparation' => AssessmentProfile::whereNull('current_version_id')->whereNull('archived_at')->where('subject_id', $class->subject_id)->exists(),
            'canManageProfiles' => Gate::allows('create', AssessmentProfile::class),
            // Uma só lista para «Associar» (turma sem perfil) e «Mudar de perfil»:
            // os perfis do ano letivo da turma, de qualquer disciplina (a da turma
            // primeiro) e, depois, os da disciplina da turma noutros anos, que
            // levam o ano no rótulo porque o mesmo nome pode existir em dois.
            'availableProfiles' => $this->availableProfiles($class),
            // Only the currently-active-or-future slot per schedule line: a
            // revision (ReviseRecurringLessonSlot) leaves the old, now-closed
            // row in place for Lessons already materialized from it to keep
            // pointing at, and without this filter it would reappear here
            // mixed in with the version that replaced it.
            'recurringLessonSlots' => $hasLessonsModule
                ? $class->recurringLessonSlots()
                    ->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today))
                    ->orderBy('day_of_week')->orderBy('starts_at')->get()->map(
                        fn (RecurringLessonSlot $slot) => [
                            'ulid' => $slot->ulid,
                            'day_of_week' => $slot->day_of_week,
                            'starts_at' => substr($slot->starts_at, 0, 5),
                            'ends_at' => substr($slot->ends_at, 0, 5),
                            'starts_on' => $slot->starts_on?->toDateString(),
                            'ends_on' => $slot->ends_on?->toDateString(),
                            'already_in_vigor' => $slot->isAlreadyInVigor($timezone),
                            'requires_versioning' => $slot->requiresVersioning($timezone),
                            // NULL = turma inteira, e é o que todos os tempos já
                            // existentes dizem. O id vai a par do rótulo porque o
                            // seletor do editor de horário casa por id.
                            'class_group_id' => $slot->class_group_id,
                            // Os tempos com a mesma chave são a mesma lição
                            // (0.145.2); o editor só a usa para agrupar.
                            'split_lesson_key' => $slot->split_lesson_key,
                            'class_group_label' => $slot->class_group_id === null
                                ? null
                                : $groupLabelsById[$slot->class_group_id] ?? null,
                        ],
                    )->values()
                : null,
            // A vigência que um tempo NOVO propõe (0.276.0): do início ao fim do ano desta turma.
            'scheduleDefaultValidity' => $hasLessonsModule ? app(DefaultValidity::class)->forYear($class->academicYear) : null,
            // A secção «Grupos». `null` — e não uma lista vazia — quando o
            // módulo das aulas não está no plano: é o mesmo sinal que
            // `recurringLessonSlots` dá, e é o que faz a secção inteira não
            // existir em vez de aparecer vazia a convidar a um clique que
            // seria recusado no servidor.
            // A data que os diálogos «Mover» e «Permutar» oferecem por omissão.
            // Vem do servidor e não do relógio do browser porque tem de cair
            // dentro do ano letivo desta turma: em setembro, antes de o ano
            // abrir, «hoje» seria recusado pela própria ação.
            'classGroupsDefaultDate' => $hasLessonsModule ? $rosterDate : null,
            'classGroups' => $hasLessonsModule
                ? $classGroups->map(fn (ClassGroup $group) => [
                    'ulid' => $group->ulid,
                    'id' => $group->id,
                    'label' => $group->label,
                    'position' => $group->position,
                    'archived' => $group->isArchived(),
                    'members_count' => $memberCounts[$group->id] ?? 0,
                ])->values()
                : null,
            // Names come from the encrypted identity — shown to the class's own
            // teacher, who is authorized. The pseudonym is what leaves the app.
            // THE CLASS AS IT STANDS. Somebody the roll says has transferred,
            // moved class, cancelled or been excluded is not part of the group
            // a teacher works with today — and is not deleted either: they are
            // listed below, under their own heading (§4, §13).
            // QUEM JÁ NÃO SE PODE REMOVER, dito antes de o professor tentar.
            //
            // Dez queries com um `IN` para a turma inteira — nunca uma por
            // aluno (EnrollmentHistory::idsWithHistoryIn explica porquê). É
            // barato o suficiente para caber aqui, e é o que evita que um
            // professor carregue três vezes no mesmo botão sem perceber
            // porque nada acontece, que foi o que aconteceu em produção.
            //
            // ISTO É APRESENTAÇÃO. A autoridade continua a ser
            // EnrollmentController::destroy(), que faz a pergunta outra vez: um
            // separador aberto há uma hora mostra o botão como estava e
            // continua a não apagar nada (§8.2).
            'students' => $class->activeEnrollments()->with('student.identity')->inClassOrder()->get()
                ->map(fn (Enrollment $enrollment) => [
                    'ulid' => $enrollment->ulid,
                    // O id numérico é o que a secção «Grupos» envia de volta:
                    // a atribuição, a mudança e a permuta falam de inscrições,
                    // e o `BelongsToCurrentOrganization` dos form requests
                    // resolve-as pela chave primária. Já é assim que
                    // `schoolClass.id` chega ao editor de horário.
                    'id' => $enrollment->id,
                    'can_be_removed' => ! in_array($enrollment->getKey(), $enrollmentsWithHistory, true),
                    // O que o professor perde se confirmar a remoção. Vazio
                    // quando não há nada a apagar e quando o aluno nem pode
                    // ser removido (o bloqueio manda).
                    'removal_discards' => in_array($enrollment->getKey(), $enrollmentsWithHistory, true)
                        ? []
                        : $discardsByEnrollment[$enrollment->getKey()] ?? [],
                    // A que grupo pertence HOJE — null é «Sem grupo», que é um
                    // estado legítimo e com nome, e não uma configuração por
                    // acabar (§9 do briefing).
                    'class_group_id' => $groupByEnrollment[$enrollment->id] ?? null,
                    // Desde quando essa pertença vale — a data que o diálogo
                    // «Mover» oferece. Num aluno de ingresso tardio é o dia em
                    // que ele entrou, e não o início do ano letivo.
                    'class_group_since' => $groupSince[$enrollment->id] ?? null,
                    'name' => optional($enrollment->student->identity)->display_name ?? '(sem identidade)',
                    // So the edit dialog opens on an empty field instead of
                    // offering "(sem identidade)" as if it were a real name.
                    'has_identity' => $enrollment->student->identity !== null,
                    ...($accompaniedStudents === null ? [] : ['accompanied' => $accompaniedStudents->has($enrollment->student_id)]),
                    'pseudonym' => $enrollment->student->pseudonym_code,
                    // The school's own identifier, when there is one. Optional
                    // everywhere except an export that needs it.
                    'process_number' => $enrollment->student->processNumber(),
                    'class_number' => $enrollment->class_number,
                    'enrolled_on' => $enrollment->enrolled_on->toDateString(),
                    'is_late_entry' => $enrollment->is_late_entry,
                    'status_label' => $enrollment->status->label(),
                    'photo_url' => $enrollment->student->photoUrl(),
                    // Só numa turma de apoio: a turma de origem e o n.º lá,
                    // lidos — nunca copiados — da inscrição de origem.
                    'origins' => $origins[$enrollment->student_id] ?? [],
                    // A frequência da disciplina — ver ClassCohort. `null`
                    // quando frequenta normalmente, e é o estado mais comum.
                    'subject_participation' => (function () use ($cohort, $enrollment) {
                        $participation = $cohort->participationOf($enrollment);

                        if ($participation === null) {
                            return null;
                        }

                        return [
                            'reason' => $participation->reason->value,
                            'reason_label' => $participation->reason->label(),
                            'reason_detail' => $participation->reason_detail,
                            'note' => $participation->note,
                            'effective_from' => $participation->effective_from->toDateString(),
                        ];
                    })(),
                    'external_result' => (function () use ($externalResultsByEnrollment, $enrollment) {
                        $result = $externalResultsByEnrollment->get($enrollment->id);

                        if ($result === null) {
                            return null;
                        }

                        return [
                            'ulid' => $result->ulid,
                            'origin' => $result->origin,
                            'level_code' => $result->level_code,
                            'numeric_value' => $result->numeric_value,
                            'recorded_on' => $result->recorded_on->toDateString(),
                        ];
                    })(),
                ]),

            // NOT DELETED, JUST NOT HERE ANY MORE. Kept visible so a teacher
            // who imported a roll and lost three names can see where they
            // went, and named by WHY they left rather than by a status code
            // (§13, §14). One query, ordered like the roll itself.
            'former_students' => $formerStudents->students($class, $canSeeExceptionHistory),
            // E09: the exceptions on a former student. Presentation only —
            // EnrollmentExceptionController asks the same policy again.
            'canGrantEnrollmentExceptions' => $canGrantEnrollmentExceptions,
            // In an institution only the head of the organization grants them;
            // a member who cannot is told so in one sentence.
            'exceptionsAreGrantedByOwner' => ! $canGrantEnrollmentExceptions && ! $class->organization->isPersonal(),
            // The history of exceptions and exits, with the justifications, for
            // whoever may grant and for the class's own non-observer teachers.
            // Null (not an empty list) for an observer: nothing to consult.
            'enrollment_exception_history' => $canSeeExceptionHistory
                ? $formerStudents->history($class)
                : null,
            // A secção «Frequência da disciplina» no ecrã da turma. O motivo
            // vem do enum, nunca escrito à mão no Vue — um valor novo no
            // domínio aparece aqui sem tocar na página.
            'subjectParticipationReasons' => array_map(
                fn (SubjectParticipationReason $reason) => ['value' => $reason->value, 'label' => $reason->label()],
                SubjectParticipationReason::cases(),
            ),
            // Esconde os botões de escrita de quem estruturalmente não os
            // pode usar (observer) — a autoridade continua a ser
            // SubjectParticipationPolicy::manage(), que o controlador volta
            // a verificar em cada pedido.
            'canManageSubjectParticipation' => $canManageParticipation,
            // «Trazer alunos de uma turma anterior»: vazio fora de uma turma normal sem alunos.
            'previousClasses' => $previousClasses,
            // «Adicionar aluno existente» só se oferece a quem já tem alunos a que recorrer
            // (as suas turmas, os que acompanha): para quem acabou de chegar, é uma
            // pesquisa vazia. O âmbito é o mesmo que a própria pesquisa usa.
            'canReuseStudents' => app(PossibleStudents::class)->scope($this->user())->exists(),
            // O cartão «Caderno da turma»: só o NÚMERO dos registos de quem
            // olha — o caderno é privado do autor, nunca se conta o de outros.
            'notebook' => [
                'count' => ClassNotebookEntry::query()
                    ->where('class_id', $class->getKey())
                    ->where('author_id', $this->user()->getKey())
                    ->count(),
            ],
        ]);
    }

    public function edit(SchoolClass $class): Response
    {
        Gate::authorize('update', $class);

        $class->load(['subject', 'academicYear']);

        return Inertia::render('classes/Edit', [
            'schoolClass' => [
                'ulid' => $class->ulid,
                'label' => $class->label,
                'is_support_class' => $class->is_support_class,
                // Shown for context, not editable here (§10.2 — year, subject
                // and grade feed reporting/profile-matching and are not safe
                // to change once a class has enrollments or instruments).
                'subject' => $class->subject->name,
                'academic_year' => $class->academicYear->label,
                'grade_level' => $class->grade_level,
            ],
        ]);
    }

    public function update(ClassRequest $request, SchoolClass $class): RedirectResponse
    {
        Gate::authorize('update', $class);

        // Only the label is editable from this form — academic_year_id,
        // subject_id and grade_level are deliberately never read from the
        // request here, regardless of what ClassRequest validated, so a
        // crafted payload cannot move a class between years/subjects.
        // «Turma de apoio» também se edita aqui: desligá-la não mexe em nenhuma
        // inscrição — só esconde a pesquisa de alunos existentes. Ausente do
        // pedido, fica como estava.
        $class->update([
            'label' => $request->validated('label'),
            'is_support_class' => $request->has('is_support_class')
                ? $request->boolean('is_support_class')
                : $class->is_support_class,
        ]);

        if ($class->wasChanged()) {
            $this->audit->record(
                'class.updated',
                $class,
                $this->user(),
                "Turma {$class->label} atualizada.",
                ['class_id' => $class->id, 'changed' => array_keys($class->getChanges())],
            );
        }

        return to_route('classes.show', $class->ulid);
    }

    /**
     * Assign (or change) the profile version a class is assessed by.
     *
     * ponytail: a plain reassignment while no results exist. Once results hang
     * off the class, §10.2 requires this to become an explicit migration with an
     * impact preview, recorded in class_profile_migrations — hence the guard.
     */
    public function updateProfile(Request $request, SchoolClass $class, GuardProfileAssociation $guard): RedirectResponse
    {
        Gate::authorize('applyProfileVersion', $class);

        $data = $request->validate([
            'assessment_profile_version_id' => ['required', new BelongsToCurrentOrganization(AssessmentProfileVersion::class)],
            // F1 (B3, B2): o perfil que o ecrã viu na turma (nulo = nenhum) e a
            // escolha explícita de um perfil de outro ano de escolaridade.
            'expected_profile_version' => ['nullable', 'string', new BelongsToCurrentOrganization(AssessmentProfileVersion::class, 'ulid')],
            'grade_level_confirmed' => ['sometimes', 'boolean'],
        ]);

        // whereKey()->firstOrFail(), not findOrFail(): findOrFail also accepts an
        // array of ids, so its return type is a model-or-collection union.
        $version = AssessmentProfileVersion::whereKey($data['assessment_profile_version_id'])->firstOrFail();

        // Os ecrãs que associam (o F1 e a ficha da turma) enviam o esperado e
        // passam pelas guardas B3/B2; um pedido sem ele comporta-se como antes.
        $guarded = $request->exists('expected_profile_version');

        // Transação curta, com a turma bloqueada: dois pedidos com o mesmo
        // esperado não ganham os dois (B3), e um arquivo feito depois de a
        // policy acima ter passado é visto aqui (R3).
        return DB::transaction(function () use ($request, $class, $version, $guard, $guarded, $data): RedirectResponse {
            $locked = SchoolClass::query()->whereKey($class->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->isArchived()) {
                return back()->withErrors(['assessment_profile_version_id' => 'Entretanto, esta turma foi arquivada. Nada foi alterado.']);
            }

            return $this->assignProfileVersion($locked, $version, $guarded
                ? $guard->refusal($locked, $locked->assessment_profile_version_id, $version, $data['expected_profile_version'] ?? null, $request->boolean('grade_level_confirmed'))
                : null);
        });
    }

    /**
     * @param  array<string, string>|null  $guardRefusal
     */
    protected function assignProfileVersion(SchoolClass $class, AssessmentProfileVersion $version, ?array $guardRefusal): RedirectResponse
    {
        // A turma que já usa esta versão não muda nada; só uma atribuição NOVA é
        // recusada se a versão está arquivada, ou é de um perfil arquivado.
        if ($version->id === $class->assessment_profile_version_id) {
            return back();
        }

        if ($guardRefusal !== null) {
            return back()->withErrors($guardRefusal);
        }

        $refusal = $version->assignmentRefusal();

        if ($refusal !== null) {
            return back()->withErrors(['assessment_profile_version_id' => $refusal]);
        }

        // A class that already has classifications cannot swap versions silently
        // (§10.2, A4): route through the auditable migration, which previews the
        // impact and records a reason. Only a class with no decisions swaps freely.
        $hasDecisions = Classification::query()
            ->whereIn('enrollment_id', $class->enrollments()->select('id'))
            ->exists();

        if ($hasDecisions) {
            return redirect()->route('classes.profile-migration.create', [
                'class' => $class->ulid,
                'to' => $version->ulid,
            ]);
        }

        $fromVersionId = $class->assessment_profile_version_id;

        $class->update(['assessment_profile_version_id' => $version->id]);

        if ((int) $fromVersionId !== (int) $version->id) {
            // Só depois do commit: a linha de auditoria tranca a organização (FK),
            // e a ordem de bloqueios do sistema é organização → turma. Inserida com
            // a turma ainda bloqueada, dava deadlock com a inscrição de alunos.
            DB::afterCommit(fn () => $this->audit->record(
                'class.updated',
                $class,
                $this->user(),
                "Perfil de avaliação da turma {$class->label} alterado.",
                ['class_id' => $class->id, 'from_profile_version_id' => $fromVersionId, 'to_profile_version_id' => $version->id],
            ));
        }

        return back();
    }

    public function activate(SchoolClass $class): RedirectResponse
    {
        // Ativar é sair da preparação; uma turma arquivada não se ativa — reativa-se pelo restauro
        // (um ato expresso), e `update` recusa-a com essa razão.
        Gate::authorize('update', $class);

        $wasActive = $class->status === ClassStatus::Active;

        $this->service->reopening(
            $class,
            function () use ($class): void {
                $class->update(['status' => ClassStatus::Active]);
            },
            'Não é possível ativar a turma «:label»: o plano permite :limit turmas (ativas ou em preparação) e esse número já foi atingido. Os dados da turma mantêm-se. Para a ativar, arquive primeiro outra turma.',
            'Não é possível ativar a turma «:label»: os alunos desta turma passariam a contar (mais :adds, com :used já ativos) e o plano permite :limit alunos ativos. Os dados da turma mantêm-se. Para a ativar, arquive primeiro outra turma com alunos.',
        );

        if (! $wasActive) {
            $this->audit->record(
                'class.activated',
                $class,
                $this->user(),
                "Turma {$class->label} ativada.",
                ['class_id' => $class->id],
            );
        }

        return back();
    }

    public function archive(SchoolClass $class): RedirectResponse
    {
        Gate::authorize('archive', $class);

        $this->archiveSchoolClass->execute($class);

        $this->audit->record(
            'class.archived',
            $class,
            $this->user(),
            "Turma {$class->label} arquivada.",
            ['class_id' => $class->id],
        );

        return back();
    }

    public function restore(SchoolClass $class): RedirectResponse
    {
        Gate::authorize('restore', $class);

        $this->archiveSchoolClass->restore($class);

        $this->audit->record(
            'class.restored',
            $class,
            $this->user(),
            "Turma {$class->label} restaurada.",
            ['class_id' => $class->id],
        );

        return back();
    }

    /**
     * Eliminar em definitivo — só depois de arquivada, só depois dos três
     * anos de retenção (SchoolClass::eligibleForPermanentDeletionAt) e só se
     * não sobrar história pedagógica nenhuma (SchoolClassHistory::blocking).
     *
     * TRÊS RECUSAS, TRÊS FRASES — nunca um 403 nem um 409. A mesma disciplina
     * de EnrollmentController::destroy(): uma restrição de negócio conhecida
     * chega como um toast normal, não como um erro genérico.
     */
    public function destroy(SchoolClass $class, SchoolClassHistory $history): RedirectResponse
    {
        Gate::authorize('delete', $class);

        // Uma turma criada por engano, ainda em preparação: sai já, sem arquivar
        // nem esperar pela retenção — desde que só tenha preparação e nenhuma
        // história (§ SchoolClassHistory::blockingInPreparation).
        if (! $class->isArchived() && $class->status === ClassStatus::Preparation) {
            $blocking = $history->blockingInPreparation($class);

            if ($blocking !== []) {
                Inertia::flash('toast', [
                    'type' => 'error',
                    'message' => $history->explainInPreparation($class->label, $blocking),
                ]);

                return back();
            }

            try {
                DB::transaction(function () use ($class, $history): void {
                    $history->clearPreparation($class);
                    $class->delete();

                    $this->audit->record(
                        'class.deleted',
                        $class,
                        $this->user(),
                        "Turma {$class->label} eliminada.",
                        ['class_id' => $class->id],
                    );
                });
            } catch (QueryException) {
                // Alguém escreveu história na turma entre a verificação e o
                // DELETE: a chave estrangeira recusa, e o professor lê isso
                // em vez de um erro 500. A transação já desfez tudo.
                Inertia::flash('toast', [
                    'type' => 'error',
                    'message' => "Não foi possível eliminar {$class->label}: a turma tem dados que têm de ser preservados.",
                ]);

                return back();
            }

            Inertia::flash('toast', ['type' => 'success', 'message' => "Turma {$class->label} eliminada."]);

            return to_route('classes.index');
        }

        if (! $class->isArchived()) {
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => 'Arquive a turma antes de a eliminar definitivamente.',
            ]);

            return back();
        }

        $eligibleAt = $class->eligibleForPermanentDeletionAt();

        if ($eligibleAt !== null && CarbonImmutable::now('Europe/Lisbon')->startOfDay()->lt($eligibleAt->startOfDay())) {
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => "Esta turma poderá ser eliminada definitivamente a partir de {$eligibleAt->format('d/m/Y')}.",
            ]);

            return back();
        }

        $blocking = $history->blocking($class);

        if ($blocking !== []) {
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => $history->explain($class->label, $blocking),
            ]);

            return back();
        }

        DB::transaction(function () use ($class): void {
            $class->delete();

            $this->audit->record(
                'class.deleted',
                $class,
                $this->user(),
                "Turma {$class->label} eliminada.",
                ['class_id' => $class->id],
            );
        });

        return to_route('classes.index');
    }

    /**
     * @return array<string, mixed>
     */
    protected function formOptions(): array
    {
        return [
            'academicYears' => AcademicYear::query()->forSchool()->orderByDesc('starts_on')->get(['id', 'label'])
                ->map(fn (AcademicYear $year) => ['id' => $year->id, 'label' => $year->label]),
            'subjects' => Subject::query()->forSchool()->orderBy('name')->get(['id', 'name'])
                ->map(fn (Subject $subject) => ['id' => $subject->id, 'label' => $subject->name]),
            // Any member can create a class, but only the owner can create the
            // year and the subject it needs — the form says which of the two
            // it is when one of the lists comes back empty.
            'canCreateAcademicYear' => $this->user()->can('create', AcademicYear::class),
            'canCreateSubject' => $this->user()->can('create', Subject::class),
            // Only activated profiles can be assigned — a class is assessed by an
            // active (frozen) version, never a draft.
            'profiles' => AssessmentProfile::suggestible()
                ->with(['subject', 'academicYear:id,label', 'gradeLevels'])
                ->orderBy('name')
                ->get()
                ->map(fn (AssessmentProfile $profile) => [
                    'version_id' => $profile->current_version_id,
                    'label' => $profile->name,
                    'subject_id' => $profile->subject_id,
                    // The form picks the year, so it is the page that puts the
                    // chosen year's profiles first and names the other years.
                    'academic_year_id' => $profile->academic_year_id,
                    'academic_year' => $profile->academicYear?->label,
                    // B2: para avisar, ao criar a turma, de um perfil de outro ano de escolaridade.
                    'grade_levels' => $profile->gradeLevels->pluck('grade_level')->values()->all(),
                ]),
        ];
    }

    /**
     * Os atalhos da página da turma (E11): as funcionalidades que já têm a sua
     * rota `classes/{class}/…`, com a turma escolhida. Apresentação — cada
     * destino volta a perguntar ao seu módulo e à sua política.
     *
     * Só o que o plano inclui e o professor pode usar: os atalhos de escrita
     * (novo elemento) ficam de fora a quem só observa a turma, e o que a
     * organização só pode consultar (módulo suspenso) mantém-se nos de leitura.
     *
     * @return list<array{key: string, label: string, href: string}>
     */
    protected function shortcuts(SchoolClass $class): array
    {
        $canWrite = Gate::allows('assess', $class);
        $readable = fn (string $module): bool => $this->entitlements->canRead($module);
        $writable = fn (string $module): bool => $this->entitlements->allows($module);
        $ulid = $class->ulid;

        $candidates = [
            ['instruments', 'Novo elemento de avaliação', "/classes/{$ulid}/instruments/create", $canWrite && $writable('instruments')],
            ['classifications', 'Classificações', "/classes/{$ulid}/classifications", $readable('results')],
            ['evaluation-sheet', 'Pauta', "/classes/{$ulid}/pauta-avaliacao", $readable('results')],
            ['results', 'Acompanhamento da turma', "/classes/{$ulid}/results/estatistica", $readable('results')],
            ['records', 'Registos', "/classes/{$ulid}/records", $readable('records')],
            ['interventions', 'Estratégias e medidas', "/classes/{$ulid}/interventions", $readable('interventions')],
            ['self-assessments', 'Autoavaliação', "/classes/{$ulid}/self-assessments", $readable('self_assessments')],
            ['lessons', 'Aulas', '/lessons?view=turma&class='.$ulid, $readable('lessons')],
        ];

        $shortcuts = [];

        foreach ($candidates as [$key, $label, $href, $visible]) {
            if ($visible) {
                $shortcuts[] = ['key' => $key, 'label' => $label, 'href' => $href];
            }
        }

        return $shortcuts;
    }

    /**
     * A entrada discreta «Enquanto esteve ausente» (E15-5): só para quem leciona a turma sem
     * ser observador, e só quando há uma substituição temporária a decorrer ou terminada há no
     * máximo `ClassOthersWork::WINDOW_DAYS` dias. Numa conta pessoal nunca há.
     *
     * @return array{label: string, href: string, from: string, to: string, current: bool, name: string|null}|null
     */
    protected function othersWorkEntry(SchoolClass $class): ?array
    {
        if (! Gate::allows('viewOthersWork', $class)) {
            return null;
        }

        $recent = app(ClassOthersWork::class)->recentSubstitution($class, $this->currentOrganization->get());

        if ($recent === null) {
            return null;
        }

        // «Enquanto esteve ausente» só faz sentido a quem esteve ausente: o titular. Para o
        // substituto e para um coprofessor é o trabalho dos outros professores.
        $isSubstitute = $recent['user_id'] === (int) $this->user()->getKey();
        $isTitular = ! $isSubstitute && $class->teachers()->whereKey($this->user()->getKey())->wherePivot('role', 'owner')->exists();

        return [
            'label' => $isTitular ? 'Enquanto esteve ausente' : 'Trabalho de outros professores',
            'href' => "/classes/{$class->ulid}/trabalho-de-outros?substituicao={$recent['ulid']}",
            'from' => $recent['from'],
            'to' => $recent['to'],
            'current' => $recent['current'],
            'name' => $isSubstitute ? null : $recent['name'],
        ];
    }

    /**
     * The turmas this teacher teaches (§23): the current organization's own
     * (SchoolClass's own global scope) via class_teachers, and nothing else.
     * Shared by index() and scheduleSetup() so this scoping is defined in
     * exactly one place rather than reimplemented per entry point.
     *
     * The question itself now lives on the model (SchoolClass::scopeTaughtBy),
     * because «Horário do Professor» asks it too and the two must never
     * disagree about whose turmas they are. The query is byte for byte the one
     * this method has always built.
     *
     * @return Builder<SchoolClass>
     */
    protected function teacherClasses(): Builder
    {
        return SchoolClass::query()->inSchool()->taughtBy($this->user());
    }

    protected function user(): User
    {
        /** @var User $user */
        $user = request()->user();

        return $user;
    }

    /**
     * Os perfis que a turma pode receber, agrupados: do ano da turma e da sua
     * disciplina, do ano da turma e de outras disciplinas, e da disciplina da
     * turma noutros anos letivos. Perfis de outro ano E de outra disciplina não
     * entram. Dentro de cada grupo, por nome. Só apresentação: quem decide é
     * `updateProfile` (e `AssessmentProfileVersion::assignmentRefusal`).
     *
     * @return array<int, array{version_id: int, label: string, group: string, same_year: bool, same_subject: bool, is_current: bool, grade_levels_label: string, grade_level_mismatch: bool}>
     */
    protected function availableProfiles(SchoolClass $class): array
    {
        $groupRank = ['same_year_subject' => 0, 'same_year_other' => 1, 'other_year_subject' => 2];

        return AssessmentProfile::suggestible()
            ->with(['subject:id,name', 'academicYear:id,label', 'currentVersion.scale', 'gradeLevels'])
            ->where(fn (Builder $query) => $query
                ->where('academic_year_id', $class->academic_year_id)
                ->orWhere('subject_id', $class->subject_id))
            ->get()
            ->map(function (AssessmentProfile $profile) use ($class, $groupRank): array {
                $version = $profile->currentVersion;
                $sameYear = $profile->academic_year_id === $class->academic_year_id;
                $sameSubject = $profile->subject_id === $class->subject_id;
                $gradeLevels = array_values($profile->gradeLevels->pluck('grade_level')->all());
                $group = match (true) {
                    $sameYear && $sameSubject => 'same_year_subject',
                    $sameYear => 'same_year_other',
                    default => 'other_year_subject',
                };

                return [
                    'rank' => $groupRank[$group],
                    'sort' => mb_strtolower($profile->name),
                    'option' => [
                        'version_id' => (int) $profile->current_version_id,
                        'label' => collect([
                            $profile->name,
                            $profile->subject?->name,
                            $version !== null ? 'versão '.$version->version_number : null,
                            $version?->scale?->name,
                            $sameYear ? null : $profile->academicYear?->label,
                        ])->filter()->implode(' · '),
                        'group' => $group,
                        'same_year' => $sameYear,
                        'same_subject' => $sameSubject,
                        'is_current' => (int) $profile->current_version_id === (int) $class->assessment_profile_version_id,
                        // B2: o ano de escolaridade, para avisar antes de confirmar.
                        'grade_levels_label' => GradeLevelLabel::forList(array_map(GuardProfileAssociation::withoutYearWord(...), $gradeLevels)),
                        'grade_level_mismatch' => GuardProfileAssociation::gradeLevelMismatch($class->grade_level, $gradeLevels),
                    ],
                ];
            })
            ->sort(fn (array $a, array $b): int => [$a['rank'], $a['sort'], $a['option']['label']] <=> [$b['rank'], $b['sort'], $b['option']['label']])
            ->map(fn (array $row): array => $row['option'])
            ->values()
            ->all();
    }

    /**
     * Que perfil, em que versão e em que escala a turma está a ser avaliada AGORA
     * — a versão da turma, não a corrente do perfil (que só a migração move).
     *
     * @return array{name: string, version_number: int, scale_name: string|null}|null
     */
    protected function profileSummary(SchoolClass $class): ?array
    {
        $version = $class->profileVersion;

        if ($version === null || $version->profile === null) {
            return null;
        }

        return [
            'name' => $version->profile->name,
            'version_number' => $version->version_number,
            'scale_name' => $version->scale?->name,
        ];
    }

    /**
     * A oferta de «Rever e aplicar alterações» — as regras vivem em
     * ClassProfileUpdateOffer, partilhadas com a autoavaliação.
     *
     * @return array{version_number: int, scale_name: string|null, review_url: string}|null
     */
    protected function profileUpdateOffer(SchoolClass $class): ?array
    {
        return $this->profileUpdateOffer->for($class);
    }
}
