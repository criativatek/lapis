<?php

namespace App\Http\Controllers;

use App\Models\AcademicYear;
use App\Models\AcademicYearStatus;
use App\Models\Accompaniment;
use App\Models\AssessmentProfile;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\Subject;
use App\Models\TeachingLevels;
use App\Models\User;
use App\Services\Dashboard\DashboardComposer;
use App\Services\HigherEducation\HigherEducationYearsOverview;
use App\Support\Entitlements\Entitlements;
use App\Support\HigherEducation\CreationRights;
use App\Support\Navigation\HigherEducationContext;
use App\Support\Retention\ResolveSelectedAcademicYear;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The teacher's home (§23.2): the day, what still needs a decision, what got
 * done, how the classes are — everything read by DashboardComposer, plus the
 * two adoption checklists. It only surfaces work already created elsewhere;
 * it decides nothing.
 */
class DashboardController extends Controller
{
    /**
     * «Também leciono no básico ou secundário»: o cartão do Ensino Superior fica dispensado até ao
     * fim da sessão. Só na sessão, sem migração; e desaparece sozinho com a primeira turma da escola.
     */
    public const HIGHER_EDUCATION_ENTRY_DISMISSED = 'dashboard_higher_education_entry_dismissed';

    public function __invoke(
        Request $request,
        ResolveSelectedAcademicYear $selectedYearResolver,
        DashboardComposer $composer,
        Entitlements $entitlements,
    ): Response {
        $teacher = $this->user();

        $academicYears = AcademicYear::query()->forSchool()->get();
        // O ANO DO PAINEL é o escolhido na barra superior (a sessão, resolvida
        // aqui UMA vez e passada ao compositor): a prontidão, os primeiros
        // passos e todos os blocos do ano leem o mesmo que o chip mostra. O ano
        // em curso da organização só serve de regresso (a faixa do hero).
        $selectedAcademicYear = $selectedYearResolver->forRequest($academicYears, $request);
        // Só as disciplinas da escola: a de uma unidade curricular do superior não conta.
        $hasSubjects = Subject::query()->forSchool()->exists();

        // A prontidão do ano e os primeiros passos leem TODAS as turmas do
        // professor (uma turma arquivada já foi criada); o painel do dia lê
        // as não arquivadas, no DashboardComposer.
        $classes = SchoolClass::query()
            ->inSchool()
            ->whereHas('teachers', fn ($query) => $query->whereKey($teacher->getKey()))
            ->with(['subject', 'academicYear'])
            ->orderByDesc('created_at')
            ->get();

        $selectedYearClasses = $selectedAcademicYear === null
            ? collect()
            : $classes->where('academic_year_id', $selectedAcademicYear->id)->values();

        // O que o compositor sabe do dia: só factos, já gated pelos módulos legíveis
        // (0.180.0). Lê-se ANTES da prontidão porque esta precisa de saber se quem
        // abre o Painel vive dos acompanhamentos (E13, incremento E).
        $dashboard = $composer->compose($teacher, null, $selectedAcademicYear);

        // Um profissional que só acompanha alunos (sem turmas neste ano): o seu
        // Painel é o dia dos apoios, e a preparação do ano — turmas, perfis — fica
        // à mão mas nunca é o seu «próximo passo» (decisões 9.7 e 9.8).
        $accompanimentOnly = $selectedYearClasses->isEmpty() && ($dashboard['accompaniment']['has_work'] ?? false) === true;

        $readiness = $this->readiness(
            $academicYears,
            $selectedAcademicYear,
            $selectedYearClasses,
            $hasSubjects,
            $accompanimentOnly,
            $entitlements->allows('classes') || $entitlements->allows('lessons'),
        );

        // Com a área EE/Inclusão ativa e nada começado (sem turmas, sem
        // acompanhamentos), a frase do topo oferece também «Novo acompanhamento»:
        // é a porta natural de quem não vai lecionar turmas. Só a quem o pode criar
        // (as mesmas políticas do ecrã de destino). Não é um bloco: a chave só
        // existe quando é verdade e o Painel dos outros não muda.
        $newAccompaniment = $this->newAccompanimentDoor($teacher, $entitlements, $selectedYearClasses, $dashboard);

        $higherEducationEntry = $this->higherEducationEntry($request, $teacher, $classes, $accompanimentOnly);

        return Inertia::render('Dashboard', [
            'teacherName' => $teacher->name,
            'readiness' => $newAccompaniment === null ? $readiness : [...$readiness, 'new_accompaniment' => $newAccompaniment],
            'firstSteps' => $this->firstSteps($teacher, $selectedYearClasses, $academicYears->isNotEmpty(), $hasSubjects, $accompanimentOnly),
            // O dia, a semana, a fila, o arrumado, as turmas e o período.
            'dashboard' => $dashboard,
            // A porta do Ensino Superior: a chave só existe quando o cartão se mostra, para o Painel
            // de quem não tem o módulo (ou já tem turmas da escola) não mudar.
            ...($higherEducationEntry === null ? [] : ['higherEducationEntry' => $higherEducationEntry]),
        ]);
    }

    /**
     * O cartão «As suas unidades curriculares ficam no Ensino Superior», no topo do Painel da escola.
     * Para quem tem acesso ao superior (a mesma regra da entrada na barra lateral) e ainda não tem
     * turmas da escola: quem lá cai à procura das unidades curriculares não fica a criar uma
     * «disciplina». Também numa instituição com o módulo: um membro sem turmas da escola é,
     * em regra, um docente do superior. Nunca numa sessão de suporte técnico, nunca a quem vive
     * dos acompanhamentos (EE/Inclusão), nem a quem disse que só leciona na escola.
     *
     * @param  Collection<int, SchoolClass>  $classes  todas as turmas da escola do professor, de todos os anos
     * @return array{href: string, units: int}|null
     */
    private function higherEducationEntry(Request $request, User $teacher, Collection $classes, bool $accompanimentOnly): ?array
    {
        if ($classes->isNotEmpty()
            || $accompanimentOnly
            || $teacher->teaching_levels === TeachingLevels::School
            || ($request->hasSession() && ($request->session()->has('impersonator_id') || $request->session()->get(self::HIGHER_EDUCATION_ENTRY_DISMISSED) === true))
            || ! app(HigherEducationContext::class)->isAvailable()) {
            return null;
        }

        // As unidades curriculares em que leciona (as mesmas da lista do superior), para a frase.
        $units = app(HigherEducationYearsOverview::class)->unitCountFor($teacher);

        // Sem unidades e sem poder criar (membro que não é o responsável, acesso só de consulta ou em
        // conclusão), o botão levaria a um ecrã vazio sem nada para fazer: não há cartão.
        if ($units === 0 && ! CreationRights::for($teacher)) {
            return null;
        }

        return ['href' => route('higher-education.index', absolute: false), 'units' => $units];
    }

    /** «Também leciono no básico ou secundário»: o cartão sai até ao fim da sessão. */
    public function dismissHigherEducationEntry(Request $request): RedirectResponse
    {
        // Numa sessão de suporte técnico o cartão nunca aparece: não há nada a dispensar.
        abort_if($request->session()->has('impersonator_id'), 403);

        $request->session()->put(self::HIGHER_EDUCATION_ENTRY_DISMISSED, true);

        return to_route('dashboard');
    }

    /**
     * @param  Collection<int, SchoolClass>  $selectedYearClasses
     * @param  array<string, mixed>  $dashboard
     * @return array{label: string, href: string}|null
     */
    private function newAccompanimentDoor(User $teacher, Entitlements $entitlements, Collection $selectedYearClasses, array $dashboard): ?array
    {
        $glance = $dashboard['accompaniment'] ?? null;

        if ($selectedYearClasses->isNotEmpty() || ! is_array($glance) || ($glance['has_work'] ?? true) !== false || ! $entitlements->allows('accompaniment')) {
            return null;
        }

        $organization = app(CurrentOrganization::class)->get();

        $mayCreate = Gate::forUser($teacher)->allows('createOwn', [Accompaniment::class, $organization])
            || Gate::forUser($teacher)->allows('assign', [Accompaniment::class, $organization]);

        return $mayCreate ? ['label' => 'Novo acompanhamento', 'href' => route('accompaniment.create', absolute: false)] : null;
    }

    /**
     * A lista «Prepare o ano letivo» — GUIA, nunca porta (decisão 9.8). Cada
     * passo diz para que serve (`tier`):
     *  - `essential`: o ano letivo, de que tudo o que é do ano depende;
     *  - `work`: disciplinas e turma, para trabalhar com turmas;
     *  - `assess`: perfil de avaliação e perfil associado a uma turma, só
     *    para AVALIAR — quem só quer horário, aulas, calendário ou registos
     *    não precisa deles.
     * `is_ready` continua a dizer que a lista TODA está cumprida (e decide só
     * se o cartão se mostra); o que deixa os blocos trabalhar é `can_work`: há
     * um ano letivo no contexto. Um passo que o utilizador não pode executar
     * (`can_act` falso: não é do responsável da organização) diz a quem pedir
     * e nunca é o «próximo passo» dele.
     *
     * @param  Collection<int, AcademicYear>  $academicYears
     * @param  Collection<int, SchoolClass>  $selectedYearClasses  as turmas do professor no ano escolhido
     * @param  bool  $accompanimentOnly  vive dos acompanhamentos e não tem turmas neste ano: os passos de turma e de avaliação nunca são o seu «próximo passo», e o ano letivo não é porta dos blocos
     * @return array{is_ready: bool, can_work: bool, has_class: bool, prepare_year?: array{label: string, href: string}, items: list<array{id: string, tier: string, name: string, description: string, completed: bool, can_act: bool, is_next: bool, cta: array{label: string, href: string}|null}>}
     */
    private function readiness(
        Collection $academicYears,
        ?AcademicYear $selectedAcademicYear,
        Collection $selectedYearClasses,
        bool $hasSubjects,
        bool $accompanimentOnly = false,
        bool $canPrepareFromOtherYears = false,
    ): array {
        // «Ano letivo ativo» segue o ano escolhido: um ano já encerrado que se
        // está a consultar não é um passo por fazer, e um rascunho (escolhido
        // ou o único que existe) pede ativação.
        $yearStatus = $selectedAcademicYear?->status;
        $hasWorkingYear = $yearStatus !== null && $yearStatus !== AcademicYearStatus::Draft;
        // Só um perfil com versão disponível serve a uma turma: um perfil ainda
        // «em preparação» não conclui o passo, mas diz-se que existe.
        $yearProfiles = fn () => AssessmentProfile::query()->where('academic_year_id', $selectedAcademicYear?->id);
        $hasAssessmentProfile = $selectedAcademicYear !== null
            && $yearProfiles()->suggestible()->exists();
        $hasProfileInPreparation = $selectedAcademicYear !== null && ! $hasAssessmentProfile
            && $yearProfiles()->exists();
        $hasClass = $selectedYearClasses->isNotEmpty();
        $classWithProfile = $selectedYearClasses->first(
            fn (SchoolClass $class): bool => $class->assessment_profile_version_id !== null
        );

        $draftAcademicYear = $yearStatus === AcademicYearStatus::Draft
            ? $selectedAcademicYear
            : $academicYears->first(fn (AcademicYear $academicYear): bool => $academicYear->status === AcademicYearStatus::Draft);
        // «Associar perfil» só é um passo que o utilizador pode dar quando a
        // página da turma lhe dá um seletor: pode aplicar uma versão a essa
        // turma (titular, turma não arquivada) E existe um perfil disponível
        // para a disciplina dela (a mesma condição de `availableProfiles` em
        // ClassController::show).
        $subjectsWithProfile = $classWithProfile === null && $selectedYearClasses->isNotEmpty()
            ? AssessmentProfile::suggestible()
                ->whereIn('subject_id', $selectedYearClasses->pluck('subject_id')->unique()->all())
                ->pluck('subject_id')
                ->all()
            : [];
        $applicableClasses = $selectedYearClasses->filter(
            fn (SchoolClass $class): bool => $this->user()->can('applyProfileVersion', $class)
        );
        $classForProfile = $applicableClasses->first(
            fn (SchoolClass $class): bool => in_array($class->subject_id, $subjectsWithProfile, true)
        );

        // Cada botão só aparece a quem pode fazer o que ele leva a fazer
        // (as mesmas políticas de firstClassStep()): um membro de instituição
        // que não é o responsável acabaria num 403 ou numa página só de
        // leitura, e por isso vê a quem pedir.
        $teacher = $this->user();
        $yearCta = $selectedAcademicYear === null
            ? ($teacher->can('create', AcademicYear::class)
                ? ['label' => 'Criar ano letivo', 'href' => route('academic-years.create')]
                : null)
            : ($draftAcademicYear !== null && $teacher->can('update', $draftAcademicYear)
                ? ['label' => 'Ativar ano letivo', 'href' => route('academic-years.edit', $draftAcademicYear)]
                : null);
        $subjectsCta = $teacher->can('create', Subject::class)
            ? ['label' => 'Configurar disciplinas', 'href' => route('subjects.index')]
            : null;
        // Um perfil e uma turma pertencem a um ano (e a turma a uma disciplina):
        // sem eles o botão levaria a um formulário que não se pode preencher.
        $profileCta = $selectedAcademicYear !== null && $teacher->can('create', AssessmentProfile::class)
            ? ['label' => $hasProfileInPreparation ? 'Tornar perfil disponível' : 'Criar ou reutilizar perfil', 'href' => route('assessment-profiles.index')]
            : null;
        $classCta = $selectedAcademicYear !== null && $hasSubjects && $teacher->can('create', SchoolClass::class)
            ? ['label' => 'Criar turma', 'href' => route('classes.create')]
            : null;
        $classProfileCta = $classForProfile === null
            ? null
            : ['label' => 'Associar perfil', 'href' => route('classes.show', $classForProfile)];

        $items = collect([
            [
                'id' => 'academic_year',
                'tier' => 'essential',
                'name' => 'Ano letivo ativo',
                'description' => match (true) {
                    $yearStatus === AcademicYearStatus::Active => 'O ano letivo está ativo.',
                    $hasWorkingYear => 'O ano letivo que está a ver já está encerrado: continua disponível para consulta.',
                    default => $yearCta === null ? 'Ainda não há um ano letivo ativo. Peça ao responsável da organização que o crie ou ative.' : 'Crie ou ative o ano letivo.',
                },
                'completed' => $hasWorkingYear,
                'cta' => $yearCta,
            ],
            [
                'id' => 'subjects',
                'tier' => 'work',
                'name' => 'Disciplinas configuradas',
                'description' => $hasSubjects
                    ? 'As disciplinas estão configuradas.'
                    : ($subjectsCta === null ? 'Ainda não existem disciplinas. Peça ao responsável da organização que as adicione.' : 'Adicione as disciplinas que leciona.'),
                'completed' => $hasSubjects,
                'cta' => $subjectsCta,
            ],
            [
                'id' => 'class',
                'tier' => 'work',
                'name' => 'Turma criada',
                'description' => match (true) {
                    $hasClass => 'Já tem uma turma neste ano.',
                    $classCta !== null => 'Crie a primeira turma deste ano.',
                    default => 'Uma turma precisa de um ano letivo e de disciplinas: fica disponível quando existirem.',
                },
                'completed' => $hasClass,
                'cta' => $classCta,
            ],
            [
                'id' => 'assessment_profile',
                'tier' => 'assess',
                'name' => 'Perfil de avaliação para este ano',
                'description' => $hasAssessmentProfile
                    ? 'Já existe um perfil disponível para este ano.'
                    : ($hasProfileInPreparation
                        ? ($profileCta === null
                            ? 'Já existe um perfil para este ano, mas ainda está em preparação. Peça ao responsável da organização que o torne disponível.'
                            : 'Já existe um perfil para este ano, mas ainda está em preparação. Torne-o disponível para o poder usar nas turmas.')
                        : match (true) {
                            // Sem ano letivo não há onde criar um perfil — falta o ano, não a permissão.
                            $selectedAcademicYear === null => 'Um perfil pertence a um ano letivo: primeiro o ano letivo.',
                            $profileCta === null => 'Ainda não existe um perfil para este ano. Peça ao responsável da organização que o crie ou reutilize.',
                            default => 'Crie ou reutilize um perfil para este ano.',
                        }),
                'completed' => $hasAssessmentProfile,
                'cta' => $profileCta,
            ],
            [
                'id' => 'class_profile',
                'tier' => 'assess',
                'name' => 'Perfil associado a uma turma',
                'description' => match (true) {
                    $classWithProfile !== null => 'Uma turma já tem um perfil associado.',
                    $selectedYearClasses->isEmpty() => 'Associe um perfil a uma das suas turmas, quando a tiver.',
                    $classForProfile !== null => 'Associe um perfil a uma das suas turmas.',
                    $applicableClasses->isEmpty() => 'Só o titular da turma associa o perfil. Peça-lho, ou peça ao responsável da organização.',
                    default => 'Ainda não há um perfil disponível para a disciplina da turma. Peça ao responsável da organização que o torne disponível.',
                },
                'completed' => $classWithProfile !== null,
                'cta' => $classProfileCta,
            ],
        ])->map(fn (array $item): array => [...$item, 'can_act' => $item['cta'] !== null]);

        // O próximo passo é o primeiro por fazer que o utilizador PODE fazer.
        // Quem só acompanha alunos não é empurrado para criar turmas nem perfis: só
        // o essencial (o ano letivo) pode ser o seu próximo passo.
        $nextItemIndex = $items->search(fn (array $item): bool => ! $item['completed'] && $item['can_act']
            && (! $accompanimentOnly || $item['tier'] === 'essential'));

        /** @param array{id: string, tier: string, name: string, description: string, completed: bool, can_act: bool, cta: array{label: string, href: string}|null} $item */
        $mapped = $items->map(function (array $item, int $index) use ($nextItemIndex): array {
            $isNext = $nextItemIndex !== false && $index === $nextItemIndex;

            return [
                ...$item,
                'is_next' => $isNext,
                'cta' => $isNext ? $item['cta'] : null,
            ];
        });

        // «Preparar este ano letivo» (9.4, 9.10): a ligação aparece numa lista que já
        // se mostra, para um ano em curso e posterior a outro, que ainda não tem
        // turmas do professor nem perfis. Deriva só do que a lista já leu (zero
        // consultas novas) e desaparece sozinha quando há uma turma ou um perfil.
        $prepareYear = ! $accompanimentOnly
            && $selectedAcademicYear !== null
            && $yearStatus === AcademicYearStatus::Active
            && ! $hasClass && ! $hasAssessmentProfile && ! $hasProfileInPreparation
            && ($profileCta !== null || $canPrepareFromOtherYears)
            && $academicYears->contains(fn (AcademicYear $year): bool => $year->starts_on < $selectedAcademicYear->starts_on)
                ? ['label' => 'Preparar este ano letivo', 'href' => route('academic-years.prepare', $selectedAcademicYear)]
                : null;

        return [
            'is_ready' => $items->every(fn (array $item): bool => $item['completed']),
            // O professor já tem turma neste ano: enquanto não tem, a lista fica
            // no topo do Painel e os «Primeiros passos» (todos de turma) esperam.
            'has_class' => $hasClass,
            // O que deixa os blocos de trabalho aparecer: há um ano letivo no
            // contexto. Sem turmas ou sem perfis, cada bloco mostra o seu
            // próprio estado vazio.
            'can_work' => $selectedAcademicYear !== null || $accompanimentOnly,
            'items' => array_values($mapped->all()),
        ] + ($prepareYear !== null ? ['prepare_year' => $prepareYear] : []) + ($accompanimentOnly
            // Quem vive dos acompanhamentos e não tem turmas: a lista nasce
            // recolhida (fica a um clique), sem pressão para criar turmas. A chave
            // só existe quando é verdade, para o Painel dos outros não mudar.
            ? ['accompaniment_only' => true]
            : []);
    }

    /**
     * "Primeiros passos" (A1a, Onboarding & Help) — whether this teacher has
     * actually STARTED USING the app, not whether the account is configured.
     * A deliberately different question from readiness() above, kept in its
     * own method/prop/ids so the two never influence one another — item 1
     * happens to read the same underlying fact as readiness()'s own `class`
     * item (reusing the collection already computed in __invoke(), not a
     * second query), but that is the only thing they share.
     *
     * Same principle as readiness(): every item is derived live from whether
     * the real thing already exists, never a stored checkbox. The one piece
     * of state this feature persists at all — `onboarding_dismissed_at` — only
     * ever says whether the card is hidden; it is never read to decide
     * whether a step is complete.
     *
     * @param  Collection<int, SchoolClass>  $currentAcademicYearClasses
     * @return array{dismissed: bool, all_done: bool, items: list<array{id: string, name: string, description: string, completed: bool, cta: array{label: string, href: string}|null}>}
     */
    private function firstSteps(User $teacher, Collection $currentAcademicYearClasses, bool $hasAcademicYear, bool $hasSubjects, bool $accompanimentOnly = false): array
    {
        $hasClass = $currentAcademicYearClasses->isNotEmpty();
        // Numa instituição, «já começou» é sobre o trabalho do próprio
        // professor: um aluno, um elemento ou um resultado de um colega não
        // contam. Na conta pessoal só há um professor, e a leitura fica como
        // era (toda a organização).
        // Só turmas da escola: uma unidade curricular do ensino superior não é «começar» no Painel.
        $taughtClassIds = SchoolClass::query()->inSchool()
            ->when(! app(CurrentOrganization::class)->get()->isPersonal(), fn ($query) => $query->taughtBy($teacher))
            ->select('classes.id');
        $enrollments = Enrollment::query()->active()->whereIn('class_id', $taughtClassIds);
        $instruments = Instrument::query()->whereIn('class_id', $taughtClassIds);
        $scores = StudentItemScore::query()->whereIn(
            'enrollment_id',
            Enrollment::query()->select('enrollments.id')->whereIn('class_id', $taughtClassIds),
        );

        $hasStudent = $enrollments->exists();
        $hasInstrument = $instruments->exists();
        $hasResult = $scores->exists();

        // Only fetched when actually needed for a CTA target below — never to
        // decide completeness, which the exists() checks above already settled.
        $classForEnrollment = $hasClass && ! $hasStudent ? $currentAcademicYearClasses->first() : null;
        $instrumentForResult = $hasInstrument && ! $hasResult ? (clone $instruments)->latest('id')->first() : null;

        [$classDescription, $classCta] = $hasClass
            ? ['Já criou a sua primeira turma.', null]
            : $this->firstClassStep($teacher, $hasAcademicYear, $hasSubjects);

        $items = [
            [
                'id' => 'class',
                'name' => 'Turma criada',
                'description' => $classDescription,
                'completed' => $hasClass,
                'cta' => $classCta,
            ],
            [
                'id' => 'student',
                'name' => 'Aluno inscrito',
                'description' => $hasStudent ? 'Já tem pelo menos um aluno inscrito.' : 'Inscreva o primeiro aluno numa turma.',
                'completed' => $hasStudent,
                'cta' => $classForEnrollment === null
                    ? null
                    : ['label' => 'Inscrever aluno', 'href' => route('classes.show', $classForEnrollment)],
            ],
            [
                'id' => 'instrument',
                'name' => 'Elemento de avaliação criado',
                'description' => $hasInstrument
                    ? 'Já criou um elemento de avaliação.'
                    : ($hasClass ? 'Crie o primeiro elemento de avaliação.' : 'Um elemento de avaliação pertence a uma turma: crie primeiro a turma.'),
                'completed' => $hasInstrument,
                // Sem turma, a escolha de turma do elemento não tem para onde ir.
                'cta' => $hasInstrument || ! $hasClass ? null : ['label' => 'Criar elemento de avaliação', 'href' => route('instruments.create-picker')],
            ],
            [
                'id' => 'result',
                'name' => 'Resultado registado',
                'description' => $hasResult ? 'Já registou pelo menos um resultado.' : 'Registe o primeiro resultado na grelha de correção.',
                'completed' => $hasResult,
                'cta' => $instrumentForResult === null
                    ? null
                    : ['label' => 'Registar resultado', 'href' => route('instruments.show', $instrumentForResult)],
            ],
        ];

        return [
            // Quem só acompanha alunos não vê o cartão de início por omissão (nada de
            // «crie a sua primeira turma» como conteúdo principal): continua
            // disponível, «Mostrar primeiros passos», sem bloquear nada.
            'dismissed' => $teacher->hasDismissedOnboarding() || $accompanimentOnly,
            'all_done' => collect($items)->every(fn (array $item): bool => $item['completed']),
            'items' => $items,
        ];
    }

    /**
     * A class belongs to an academic year and a subject, so «Criar turma» is
     * only the right next step once both exist — otherwise the form opens with
     * two empty required selects. Same order as readiness(): year, then
     * subjects. Only the organization's owner can create either (the policies),
     * so for anyone else the step says whom to ask instead of offering a
     * button that ends in a 403.
     *
     * @return array{0: string, 1: array{label: string, href: string}|null}
     */
    private function firstClassStep(User $teacher, bool $hasAcademicYear, bool $hasSubjects): array
    {
        if (! $hasAcademicYear) {
            return $teacher->can('create', AcademicYear::class)
                ? ['Antes da primeira turma, crie o ano letivo.', ['label' => 'Criar ano letivo', 'href' => route('academic-years.create')]]
                : ['Ainda não existe um ano letivo. Peça ao responsável da organização que o crie.', null];
        }

        if (! $hasSubjects) {
            return $teacher->can('create', Subject::class)
                ? ['Antes da primeira turma, adicione as disciplinas que leciona.', ['label' => 'Adicionar disciplina', 'href' => route('subjects.index')]]
                : ['Ainda não existem disciplinas. Peça ao responsável da organização que as adicione.', null];
        }

        return ['O primeiro passo: crie a sua primeira turma.', ['label' => 'Criar turma', 'href' => route('classes.create')]];
    }

    protected function user(): User
    {
        /** @var User $user */
        $user = request()->user();

        return $user;
    }
}
