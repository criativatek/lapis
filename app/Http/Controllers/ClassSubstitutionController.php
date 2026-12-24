<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\ClassStatus;
use App\Models\ClassSubstitution;
use App\Models\ClassSubstitutionEndReason;
use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Classes\ClassSubstitutions;
use App\Services\Classes\ClassTeachingHistory;
use App\Support\Classes\ClassSubstitutionException;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «Substituições» — o responsável de uma instituição inicia, altera e termina substituições
 * temporárias e passa a titularidade de uma turma (product-direction §2.7).
 *
 * O QUE ESTAS PÁGINAS MOSTRAM: a turma, a disciplina, o ano letivo, quem lhe está ligado e com
 * que papel, e as datas. NUNCA conteúdo pedagógico: gerir quem leciona uma turma não abre a
 * turma a quem gere (`SchoolClassPolicy::view` continua a ser «só as minhas turmas»).
 *
 * Uma só habilidade, `manageSubstitutions`, para tudo o que é do responsável. Numa conta
 * pessoal não há substituições: 404. As escritas recusam-se durante uma sessão de suporte.
 */
class ClassSubstitutionController extends Controller
{
    use RefusesDuringImpersonation;

    public function __construct(
        protected CurrentOrganization $currentOrganization,
        protected ClassSubstitutions $substitutions,
        protected ClassTeachingHistory $teachingHistory,
    ) {}

    public function index(): Response
    {
        $organization = $this->authorizedOrganization();
        $today = $organization->today();

        $classes = SchoolClass::query()->inSchool()
            ->notArchived()
            ->whereIn('status', [ClassStatus::Preparation, ClassStatus::Active])
            ->whereHas('teachers')
            ->with(['subject', 'academicYear'])
            ->orderBy('label')
            ->get();

        $current = $this->currentSubstitutions($classes->modelKeys());
        $teams = $this->substitutions->teamsOf($classes->modelKeys());

        return Inertia::render('classes/substitutions/Index', [
            'classes' => $classes->map(fn (SchoolClass $class): array => [
                ...$this->summary($class, $teams[(int) $class->getKey()] ?? []),
                'substitutions' => $this->present($current[(int) $class->getKey()] ?? [], $today),
            ])->values(),
            'unassigned' => SchoolClass::query()->inSchool()->needingReassignment()->count(),
        ]);
    }

    public function show(SchoolClass $class): Response
    {
        $organization = $this->authorizedOrganization();
        $today = $organization->today();
        $class->load(['subject', 'academicYear']);

        $current = $this->currentSubstitutions([$class->getKey()])[(int) $class->getKey()] ?? [];
        $team = $this->substitutions->teamsOf([$class->getKey()])[(int) $class->getKey()] ?? [];
        $roles = array_column($team, 'role', 'id');

        return Inertia::render('classes/substitutions/Show', [
            'schoolClass' => [
                ...$this->summary($class, $team),
                'open' => ! $class->isArchived() && in_array($class->status, [ClassStatus::Preparation, ClassStatus::Active], true),
                'teachers' => array_map(fn (array $teacher): array => ['name' => $teacher['name'], 'role' => $teacher['label']], $team),
                'substitutions' => $this->present($current, $today),
            ],
            // Quem pode ser substituto: membros que ainda não estão ligados à turma. Quem pode
            // receber a titularidade: qualquer membro que não seja já titular.
            'members' => $organization->members()->orderBy('name')->get()->map(fn (User $member): array => [
                'id' => (int) $member->getKey(),
                'name' => $member->name,
                'in_class' => isset($roles[(int) $member->getKey()]),
                'titular' => ($roles[(int) $member->getKey()] ?? null) === 'owner',
            ])->values(),
            'today' => $today->toDateString(),
            'history' => $this->teachingHistory->timelinesOf([$class->getKey()], $organization->timezone)[(int) $class->getKey()] ?? [],
        ]);
    }

    public function store(Request $request, SchoolClass $class): RedirectResponse
    {
        $organization = $this->authorizedOrganization();
        $this->refuseDuringImpersonation($request);

        $validated = $request->validate([
            'member' => ['required', 'integer'],
            'expected_end_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $substitute = $organization->members()->whereKey((int) $validated['member'])->firstOrFail();

        try {
            $this->substitutions->start($class, $substitute, $validated['expected_end_on'] ?? null, $validated['ends_on'] ?? null, $this->actor($request));
        } catch (ClassSubstitutionException $exception) {
            return back()->withErrors(['member' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Substituição iniciada.')]);

        return back();
    }

    public function update(Request $request, SchoolClass $class, ClassSubstitution $substitution): RedirectResponse
    {
        $this->authorizedOrganization();
        $this->refuseDuringImpersonation($request);
        abort_unless((int) $substitution->class_id === (int) $class->getKey(), 404);

        $validated = $request->validate([
            'expected_end_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d'],
        ]);

        try {
            $this->substitutions->changeDates($substitution, $validated['expected_end_on'] ?? null, $validated['ends_on'] ?? null, $this->actor($request));
        } catch (ClassSubstitutionException $exception) {
            return back()->withErrors(['ends_on' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Datas alteradas.')]);

        return back();
    }

    public function destroy(Request $request, SchoolClass $class, ClassSubstitution $substitution): RedirectResponse
    {
        $this->authorizedOrganization();
        $this->refuseDuringImpersonation($request);
        abort_unless((int) $substitution->class_id === (int) $class->getKey(), 404);

        $this->substitutions->end($substitution, ClassSubstitutionEndReason::Ended, $this->actor($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Terminada. O acesso à turma cessou.')]);

        return back();
    }

    public function transfer(Request $request, SchoolClass $class): RedirectResponse
    {
        $organization = $this->authorizedOrganization();
        $this->refuseDuringImpersonation($request);

        $validated = $request->validate([
            'member' => ['required', 'integer'],
            'handover' => ['sometimes', 'boolean'],
            'handover_ends_on' => ['nullable', 'required_if:handover,true', 'date_format:Y-m-d'],
        ]);

        $newOwner = $organization->members()->whereKey((int) $validated['member'])->firstOrFail();
        $handoverEndsOn = ($validated['handover'] ?? false) ? ($validated['handover_ends_on'] ?? null) : null;

        try {
            $this->substitutions->transferOwnership($class, $newOwner, $handoverEndsOn, $this->actor($request));
        } catch (ClassSubstitutionException $exception) {
            return back()->withErrors(['member' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Titularidade passada.')]);

        return back();
    }

    /**
     * A própria pessoa sai da substituição ou da passagem de testemunho em que está: não
     * precisa do responsável para deixar de ter acesso. Quem não tem nenhuma em vigor nesta
     * turma recebe 404.
     */
    public function withdraw(Request $request, SchoolClass $class): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        $user = $this->actor($request);

        $substitution = ClassSubstitution::query()
            ->current()
            ->where('class_id', $class->getKey())
            ->where('user_id', $user->getKey())
            ->firstOrFail();

        $this->substitutions->end($substitution, ClassSubstitutionEndReason::Withdrawn, $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Deixou de ter acesso a esta turma.')]);

        return to_route('classes.index');
    }

    private function authorizedOrganization(): Organization
    {
        $organization = $this->currentOrganization->get();

        abort_unless($organization->type === OrganizationType::Institutional, 404);
        Gate::authorize('manageSubstitutions', $organization);

        return $organization;
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /**
     * @param  array<int, int|string>  $classIds
     * @return array<int, list<ClassSubstitution>> por id de turma
     */
    private function currentSubstitutions(array $classIds): array
    {
        $byClass = [];

        foreach (ClassSubstitution::query()->current()->whereIn('class_id', $classIds)->with('user')->orderBy('id')->get() as $substitution) {
            $byClass[(int) $substitution->class_id][] = $substitution;
        }

        return $byClass;
    }

    /**
     * @param  list<array{id: int, name: string|null, role: string, label: string}>  $team
     * @return array{ulid: string, label: string, subject: string|null, academic_year: string, titulars: list<string|null>}
     */
    private function summary(SchoolClass $class, array $team): array
    {
        $titulars = [];

        foreach ($team as $teacher) {
            if ($teacher['role'] === 'owner') {
                $titulars[] = $teacher['name'];
            }
        }

        return [
            'ulid' => $class->ulid,
            'label' => $class->label,
            'subject' => $class->subject?->name,
            'academic_year' => $class->academicYear->label,
            'titulars' => $titulars,
        ];
    }

    /**
     * @param  list<ClassSubstitution>  $substitutions
     * @return list<array{ulid: string, kind: string, name: string|null, starts_on: string, expected_end_on: string|null, ends_on: string|null, pending: array{tone: string, label: string}|null}>
     */
    private function present(array $substitutions, CarbonImmutable $today): array
    {
        $presented = [];

        foreach ($substitutions as $substitution) {
            $presented[] = [
                'ulid' => $substitution->ulid,
                'kind' => $substitution->kind->value,
                'name' => $substitution->user === null ? null : $this->nameOf($substitution->user),
                'starts_on' => $substitution->starts_on->toDateString(),
                'expected_end_on' => $substitution->expected_end_on?->toDateString(),
                'ends_on' => $substitution->ends_on?->toDateString(),
                'pending' => $this->pending($substitution, $today),
            ];
        }

        return $presented;
    }

    /**
     * A pendência do responsável: o fim previsto que passou (ou está a chegar) sem um fim
     * efetivo que o resolva, e o fim efetivo que está a chegar. Só informação — nada aqui
     * retira acesso.
     *
     * @return array{tone: string, label: string}|null
     */
    private function pending(ClassSubstitution $substitution, CarbonImmutable $today): ?array
    {
        $daysTo = fn (CarbonImmutable $date): int => (int) $today->diffInDays($date, false);

        if ($substitution->ends_on !== null) {
            $days = $daysTo(CarbonImmutable::parse($substitution->ends_on->toDateString(), $today->timezone));

            return match (true) {
                $days < 0 => ['tone' => 'warning', 'label' => (string) __('Fim efetivo ultrapassado: o acesso cessa no próximo pedido')],
                $days === 0 => ['tone' => 'warning', 'label' => (string) __('Termina hoje')],
                $days === 1 => ['tone' => 'info', 'label' => (string) __('Termina amanhã')],
                $days <= 7 => ['tone' => 'info', 'label' => (string) __('Termina em :days dias', ['days' => $days])],
                default => null,
            };
        }

        if ($substitution->expected_end_on === null) {
            return null;
        }

        $days = $daysTo(CarbonImmutable::parse($substitution->expected_end_on->toDateString(), $today->timezone));

        return match (true) {
            $days < 0 => ['tone' => 'warning', 'label' => (string) __('Fim previsto ultrapassado')],
            $days === 0 => ['tone' => 'info', 'label' => (string) __('Fim previsto hoje')],
            $days === 1 => ['tone' => 'info', 'label' => (string) __('Fim previsto amanhã')],
            $days <= 7 => ['tone' => 'info', 'label' => (string) __('Fim previsto em :days dias', ['days' => $days])],
            default => null,
        };
    }

    private function nameOf(User $user): ?string
    {
        return $user->anonymized_at === null ? $user->name : null;
    }
}
