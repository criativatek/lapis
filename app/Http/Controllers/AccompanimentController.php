<?php

namespace App\Http\Controllers;

use App\Actions\Accompaniments\CreateAccompaniment;
use App\Actions\Accompaniments\EndAccompaniment;
use App\Actions\Accompaniments\UpdateAccompanimentContent;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\AcademicYear;
use App\Models\Accompaniment;
use App\Models\AccompanimentResponsibility;
use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\GoalStatus;
use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentGoal;
use App\Models\User;
use App\Services\Accompaniment\AccompanimentListFilters;
use App\Services\Accompaniment\AccompanimentSyntheses;
use App\Services\Accompaniment\SupportStudentSlice;
use App\Services\Students\PossibleStudents;
use App\Support\Accompaniment\StudentAccess;
use App\Support\Retention\ResolveSelectedAcademicYear;
use App\Support\Students\DuplicateStudentsHint;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «Acompanhamento → Alunos acompanhados» (E13, incremento C): os acompanhamentos
 * do próprio utilizador na organização corrente, e a criação, edição e fim de um.
 *
 * AUTORIZAÇÃO NO SERVIDOR, em duas portas e só nelas:
 *  - AccompanimentPolicy diz QUEM cria (a própria pessoa numa conta pessoal; o
 *    responsável numa instituição), edita o conteúdo e termina;
 *  - StudentPolicy diz SE o aluno pode ser objeto de um acompanhamento criado
 *    pelo próprio (um aluno de uma turma que leciona).
 *
 * UMA INSTITUIÇÃO NUNCA DÁ AOS PROFISSIONAIS UMA PESQUISA DA ORGANIZAÇÃO. O
 * responsável escolhe o aluno NAVEGANDO por turmas (turma → alunos) ou por um
 * identificador exato (o pseudónimo): é a mesma identificação que já lê quando
 * decide exceções de inscrição e retificações (E09, 0.182.0). O que lê ao
 * atribuir é o mínimo — rótulo da turma e a identificação do aluno — e nenhuma
 * fotografia, resultado ou nota.
 */
class AccompanimentController extends Controller
{
    use RefusesDuringImpersonation;

    /** O máximo de acompanhamentos que a lista própria mostra de uma vez. */
    public const MAX_ROWS = 200;

    public function __construct(
        protected CurrentOrganization $currentOrganization,
        protected CreateAccompaniment $creator,
        protected EndAccompaniment $ending,
        protected UpdateAccompanimentContent $updateContent,
        protected SupportStudentSlice $supportSlice,
        protected StudentAccess $access,
        protected AccompanimentSyntheses $syntheses,
        protected AccompanimentListFilters $listFilters,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Accompaniment::class);

        $user = $this->user($request);
        $organization = $this->currentOrganization->get();
        $filter = $request->query('estado') === 'terminados' ? 'terminados' : 'vigentes';
        $day = $organization->today();
        $today = $day->toDateString();

        // OS FILTROS (EE03) só estreitam a lista própria; os inválidos ignoram-se
        // (AccompanimentListFilters). O contexto (alunos de hoje e as suas turmas de
        // agora) lê-se uma vez e serve a validação, o filtro e as opções.
        $filterContext = $this->listFilters->context($user, $day);
        $filters = $this->listFilters->parse($request->query(), $filter, $filterContext);

        $listQuery = Accompaniment::query()
            ->forProfessional($user)
            ->when($filter === 'vigentes', fn (Builder $query) => $query
                ->whereNull('ended_at')
                ->where(fn (Builder $inner) => $inner->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today)))
            ->when($filter === 'terminados', fn (Builder $query) => $query
                ->where(fn (Builder $inner) => $inner->whereNotNull('ended_at')->orWhereDate('ends_on', '<', $today)));
        $this->listFilters->apply($listQuery, $filters, $filterContext, $user, $day);

        $total = (clone $listQuery)->count();

        $accompaniments = $listQuery
            ->with('student.identity')
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            // LIMITADA: a página mostra, e decifra, no máximo MAX_ROWS linhas (as mais recentes).
            ->limit(self::MAX_ROWS + 1)
            ->get();

        $truncated = $accompaniments->count() > self::MAX_ROWS;
        $accompaniments = $accompaniments->take(self::MAX_ROWS)->values();

        $studentIds = $accompaniments->pluck('student_id')->unique()->all();

        // Uma consulta para as turmas de todos, e outra para saber em que alunos
        // o utilizador leciona: nada por linha.
        $enrollments = $studentIds === [] ? collect() : Enrollment::query()
            ->inSchool()
            ->whereIn('student_id', $studentIds)
            ->with('schoolClass.academicYear')
            ->get()
            ->groupBy('student_id');
        $taught = SchoolClass::query()->inSchool()->taughtBy($user)->pluck('id')->all();

        // O próximo apoio de cada aluno, com discrição (incremento D): duas consultas para todos.
        $nextSupports = $this->supportSlice->plannedMany(
            $accompaniments->filter(fn (Accompaniment $accompaniment): bool => $accompaniment->isCurrent())->pluck('student_id')->unique()->map(fn ($id): int => (int) $id)->values()->all(),
            $user,
        );

        // AS SÍNTESES DO PRÓPRIO nos acompanhamentos já não vigentes (adenda C1; ReportPolicy):
        // abre-as, só para ler, enquanto lê a história do aluno (StudentAccess). Sem essa
        // história, nem a ligação — a ficha do aluno continua fechada. Três consultas para
        // todos.
        $past = $accompaniments->reject(fn (Accompaniment $accompaniment): bool => $accompaniment->isCurrent());
        $readable = $this->access->readsAccompanimentHistoryOf(
            $user,
            $past->pluck('student_id')->map(fn ($id): int => (int) $id)->unique()->values()->all(),
        );
        $ownSyntheses = $this->syntheses->ownByAccompaniment($user, $past
            ->filter(fn (Accompaniment $accompaniment): bool => isset($readable[(int) $accompaniment->student_id]))
            ->map(fn (Accompaniment $accompaniment): int => (int) $accompaniment->getKey())
            ->values()
            ->all());

        // TERMINAR NÃO CONCLUI OBJETIVOS (§10.19): os «Em curso» de cada acompanhamento que ainda
        // se pode terminar ficam «Por rever» — a confirmação diz quantos. Uma consulta para todos;
        // são objetivos do próprio acompanhamento de quem lê (GOALS_ACTIVE).
        $goalsInProgress = StudentGoal::query()
            ->whereIn('accompaniment_id', $accompaniments->whereNull('ended_at')->modelKeys())
            ->where('status', GoalStatus::InProgress->value)
            ->selectRaw('accompaniment_id, count(*) as total')
            ->groupBy('accompaniment_id')
            ->pluck('total', 'accompaniment_id');

        $rows = $accompaniments->map(function (Accompaniment $accompaniment) use ($enrollments, $taught, $user, $today, $nextSupports, $ownSyntheses, $goalsInProgress): array {
            $current = $accompaniment->isCurrent();
            $student = $accompaniment->student;
            $classes = $enrollments->get($accompaniment->student_id, collect());
            $teaches = $classes->contains(fn (Enrollment $enrollment): bool => in_array((int) $enrollment->class_id, $taught, true));

            // Terminado (ou ainda por começar) e sem outra relação com o aluno: só o
            // pseudónimo. A identificação como foi escolhida lê-se enquanto se
            // acompanha, não depois (D8, minimização).
            $identifiable = $current || $teaches;

            return [
                'ulid' => $accompaniment->ulid,
                'student_ulid' => $current ? $student->ulid : null,
                'identification' => $identifiable ? $student->identificationLabel() : $student->pseudonym_code,
                'responsibility_label' => $accompaniment->responsibilitiesLabel(),
                'starts_on' => $accompaniment->starts_on->toDateString(),
                'ends_on' => $accompaniment->ends_on?->toDateString(),
                'state' => $accompaniment->ended_at !== null || ($accompaniment->ends_on !== null && $accompaniment->ends_on->toDateString() < $today)
                    ? 'ended'
                    : ($current ? 'current' : 'scheduled'),
                'classes' => $current
                    ? $classes->map(fn (Enrollment $enrollment): string => $enrollment->schoolClass->label.' · '.$enrollment->schoolClass->academicYear->label)->unique()->values()->all()
                    : [],
                'next_support' => $current ? ($nextSupports[(int) $accompaniment->student_id][0] ?? null) : null,
                'syntheses' => $current ? [] : ($ownSyntheses[(int) $accompaniment->getKey()] ?? []),
                'can_edit' => Gate::forUser($user)->allows('updateContent', $accompaniment),
                'can_edit_terms' => Gate::forUser($user)->allows('updateTerms', $accompaniment),
                'can_end' => $accompaniment->ended_at === null && Gate::forUser($user)->allows('end', $accompaniment),
                'goals_in_progress' => (int) ($goalsInProgress[$accompaniment->getKey()] ?? 0),
            ];
        })->values()->all();

        return Inertia::render('accompaniment/Index', [
            'accompaniments' => $rows,
            'truncated' => $truncated,
            'total' => $total,
            'filter' => $filter,
            'filters' => $filters,
            // Uma função: uma visita parcial (`only`) que não as peça não as recalcula.
            'filterOptions' => fn (): array => $this->listFilters->options($filterContext, $organization, $day),
            'canCreate' => $this->mayCreate($user, $organization),
            'area' => $this->areaFor($user, $organization),
            'canMergeStudents' => DuplicateStudentsHint::canMerge($user),
            'duplicateStudents' => DuplicateStudentsHint::count($user),
        ]);
    }

    public function create(Request $request, ResolveSelectedAcademicYear $resolveYear): Response
    {
        $user = $this->user($request);
        $organization = $this->currentOrganization->get();
        $institutional = $organization->type === OrganizationType::Institutional;

        $this->authorizeCreation($user, $organization);

        $classes = SchoolClass::query()
            ->inSchool()
            ->when(! $institutional, fn (Builder $query) => $query->taughtBy($user))
            ->with(['subject', 'academicYear'])
            ->get()
            ->sortBy([['academic_year_id', 'desc'], ['label', 'asc']])
            ->values();

        $selected = $classes->firstWhere('ulid', (string) $request->query('turma', ''));
        $code = $institutional ? strtoupper(trim((string) $request->query('codigo', ''))) : '';

        $students = collect();

        if ($selected !== null) {
            $students = Student::query()
                ->whereHas('enrollments', fn (Builder $query) => $query
                    ->where('class_id', $selected->getKey())
                    ->where('status', EnrollmentStatus::Active))
                ->with(['identity', 'enrollments' => fn ($query) => $query->where('class_id', $selected->getKey())])
                ->get();
        } elseif ($code !== '') {
            $students = Student::query()->where('pseudonym_code', $code)->with('identity')->get();
        }

        return Inertia::render('accompaniment/Create', [
            'mode' => $institutional ? 'institution' : 'personal',
            'classes' => $classes->map(fn (SchoolClass $class): array => [
                'ulid' => $class->ulid,
                'label' => $class->label,
                'subject' => $class->subject->name,
                'academic_year' => $class->academicYear->label,
            ])->all(),
            'selectedClass' => $selected?->ulid,
            'code' => $code,
            'students' => $students->map(fn (Student $student): array => [
                'ulid' => $student->ulid,
                'identification' => $student->identificationLabel(),
                'pseudonym' => $student->pseudonym_code,
                'class_number' => $student->enrollments->first()?->class_number,
            ])->sortBy('class_number')->values()->all(),
            'members' => $institutional
                ? $organization->members()->orderBy('name')->get()->map(fn (User $member): array => [
                    'id' => $member->getKey(),
                    'name' => $member->name,
                ])->all()
                : [],
            'canCreateStudent' => ! $institutional,
            // Conta pessoal com alunos seus (com ou sem turma): a pesquisa deles fica à vista. Só a
            // organização atual (âmbito do tenant), sem leituras cruzadas.
            'hasOwnStudents' => ! $institutional && Student::query()->exists(),
            'responsibilities' => AccompanimentResponsibility::options(),
            'today' => $organization->today()->toDateString(),
            'defaultDates' => $this->defaultDates($selected->academicYear ?? $resolveYear->forRequest(AcademicYear::query()->forSchool()->orderByDesc('starts_on')->get(), $request)),
            'area' => $this->areaFor($user, $organization),
        ]);
    }

    /**
     * As datas que um acompanhamento NOVO propõe (0.283.0): do primeiro ao último dia do ano letivo
     * configurado — o da turma escolhida, ou o do contexto (chip da barra superior, ou o em curso).
     * Só preenchem o formulário de criação; são editáveis e o fim pode ficar vazio. Sem ano letivo,
     * o formulário fica como antes (início hoje, sem fim).
     *
     * @return array{starts_on: string, ends_on: string, label: string}|null
     */
    protected function defaultDates(?AcademicYear $year): ?array
    {
        if ($year === null) {
            return null;
        }

        return [
            'starts_on' => $year->starts_on->toDateString(),
            'ends_on' => $year->ends_on->toDateString(),
            'label' => $year->label,
        ];
    }

    /**
     * Numa conta pessoal, a pesquisa por nome ou pseudónimo entre os alunos da
     * própria conta, com e sem turma (PossibleStudents). POST, para o nome nunca
     * ir no URL. Numa instituição não existe: o profissional navega por turmas.
     */
    public function searchStudents(Request $request, PossibleStudents $possible): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeCreation($user, $this->currentOrganization->get());
        $this->abortInInstitution();

        $data = $request->validate(['q' => ['nullable', 'string', 'max:100']]);

        return response()->json(['data' => $possible->search($user, (string) ($data['q'] ?? ''))]);
    }

    /**
     * «Já existe um aluno parecido?», antes de criar um aluno novo sem turma. Um
     * pseudónimo puro não tem nome a comparar e devolve vazio.
     */
    public function possibleStudents(Request $request, PossibleStudents $possible): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeCreation($user, $this->currentOrganization->get());
        $this->abortInInstitution();

        $data = $request->validate(['name' => ['nullable', 'string', 'max:120']]);

        return response()->json(['data' => $possible->candidates($user, $data['name'] ?? null)]);
    }

    public function store(Request $request, PossibleStudents $possible): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);

        $user = $this->user($request);
        $organization = $this->currentOrganization->get();
        $institutional = $organization->type === OrganizationType::Institutional;

        $this->authorizeCreation($user, $organization);

        $validated = $request->validate([
            'mode' => ['required', Rule::in(['existing', 'new'])],
            'student' => ['required_if:mode,existing', 'nullable', 'string', 'size:26'],
            'identification_kind' => ['required_if:mode,new', 'nullable', Rule::in(['pseudonym', 'initials', 'name'])],
            'identification_text' => ['nullable', 'string', 'max:120'],
            // «É outro aluno: criar novo» — o professor viu os parecidos e decidiu.
            'confirm_new' => ['nullable', 'boolean'],
            'professional_id' => [$institutional ? 'required' : 'nullable', 'integer'],
            // A LISTA de responsabilidades (uma ou mais). A chave antiga `responsibility` continua
            // a ser aceite como lista de uma (páginas abertas antes da atualização).
            'responsibilities' => ['required_without:responsibility', 'nullable', 'array', 'min:1', 'max:'.count(AccompanimentResponsibility::cases())],
            'responsibilities.*' => ['distinct', Rule::enum(AccompanimentResponsibility::class)],
            'responsibility' => ['required_without:responsibilities', 'nullable', Rule::enum(AccompanimentResponsibility::class)],
            'starts_on' => ['nullable', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'purpose' => ['nullable', 'string', 'max:1000'],
            'shared_note' => ['nullable', 'string', 'max:2000'],
        ], ['responsibilities.required_without' => __('Escolha pelo menos uma responsabilidade.'), 'responsibilities.min' => __('Escolha pelo menos uma responsabilidade.')]);

        // Quem acompanha: numa instituição, o membro escolhido; numa conta
        // pessoal, sempre o próprio.
        $professional = $institutional
            ? $organization->members()->whereKey((int) $validated['professional_id'])->first()
            : $user;

        if ($professional === null) {
            return back()->withErrors(['professional_id' => __('Escolha um membro da organização.')]);
        }

        // Numa instituição quem atribui não escreve o conteúdo: a finalidade e a
        // informação partilhada são de quem acompanha.
        $data = $institutional
            ? array_diff_key($validated, array_flip(['purpose', 'shared_note']))
            : $validated;

        if ($validated['mode'] === 'new') {
            if ($institutional) {
                abort(403, __('Só se criam alunos num acompanhamento numa conta pessoal.'));
            }

            $kind = (string) $validated['identification_kind'];
            $text = trim((string) ($validated['identification_text'] ?? ''));

            if ($kind !== 'pseudonym' && $text === '') {
                return back()->withErrors(['identification_text' => __('Indique as iniciais ou o nome, ou escolha só o pseudónimo.')])->withInput();
            }

            // Um aluno tem uma identidade única: havendo um parecido ao alcance de quem
            // regista, só se cria um novo depois de o confirmar. Sem nomes na sessão.
            if ($kind !== 'pseudonym' && ! $request->boolean('confirm_new')
                && $possible->candidates($user, $text) !== []) {
                return back()->withErrors(['possible_duplicates' => __('Já existe um aluno parecido.')]);
            }

            $accompaniment = $this->creator->forNewStudent($organization, ['kind' => $kind, 'text' => $text], $professional, $user, $data);
        } else {
            $student = Student::query()->where('ulid', (string) $validated['student'])->first();

            // Um aluno desconhecido, de outra organização ou que o utilizador não
            // pode escolher é indistinguível de um que não existe.
            abort_if($student === null, 404);

            if (! $institutional) {
                Gate::authorize('accompany', $student);
            }

            $accompaniment = $this->creator->forExistingStudent($organization, $student, $professional, $user, $data);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Acompanhamento criado.']);

        return redirect()->route('accompaniment.list', $institutional ? ['estado' => 'vigentes'] : []);
    }

    public function edit(Request $request, Accompaniment $accompaniment): Response
    {
        Gate::authorize('updateContent', $accompaniment);

        $organization = $this->currentOrganization->get();

        return Inertia::render('accompaniment/Edit', [
            'accompaniment' => [
                'ulid' => $accompaniment->ulid,
                'responsibility_label' => $accompaniment->responsibilitiesLabel(),
                'purpose' => $accompaniment->purpose,
                'shared_note' => $accompaniment->shared_note,
            ],
            'area' => $this->areaFor($this->user($request), $organization),
        ]);
    }

    public function update(Request $request, Accompaniment $accompaniment): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);

        Gate::authorize('updateContent', $accompaniment);

        $validated = $request->validate([
            'purpose' => ['nullable', 'string', 'max:1000'],
            'shared_note' => ['nullable', 'string', 'max:2000'],
        ]);

        $this->updateContent->update($accompaniment, $this->user($request), $validated['purpose'] ?? null, $validated['shared_note'] ?? null);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Acompanhamento atualizado.']);

        return redirect()->route('accompaniment.list');
    }

    public function end(Request $request, Accompaniment $accompaniment): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);

        Gate::authorize('end', $accompaniment);

        $this->ending->end($accompaniment, $this->user($request));

        // Terminar nunca conclui objetivos: os «Em curso» ficam «Por rever» (§10.19).
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Acompanhamento terminado. Os objetivos em curso não foram concluídos: ficam «Por rever».']);

        return back();
    }

    /**
     * O profissional pode escolher «Novo acompanhamento»? Numa conta pessoal, o
     * próprio; numa instituição, só quem atribui.
     */
    private function mayCreate(User $user, Organization $organization): bool
    {
        return Gate::forUser($user)->allows('createOwn', [Accompaniment::class, $organization])
            || Gate::forUser($user)->allows('assign', [Accompaniment::class, $organization]);
    }

    private function abortInInstitution(): void
    {
        abort_if($this->currentOrganization->get()->type === OrganizationType::Institutional, 404);
    }

    private function authorizeCreation(User $user, Organization $organization): void
    {
        if ($organization->type === OrganizationType::Institutional) {
            Gate::authorize('assign', [Accompaniment::class, $organization]);

            return;
        }

        Gate::authorize('createOwn', [Accompaniment::class, $organization]);
    }

    /**
     * Que separadores da área este utilizador vê. Só os que existem.
     *
     * @return array{organization: bool}
     */
    private function areaFor(User $user, Organization $organization): array
    {
        return [
            'organization' => Gate::forUser($user)->allows('viewOrganizationAssignments', [Accompaniment::class, $organization]),
        ];
    }

    protected function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
