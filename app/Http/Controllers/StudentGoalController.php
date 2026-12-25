<?php

namespace App\Http\Controllers;

use App\Actions\Accompaniments\Goals\ChangeStudentGoalStatus;
use App\Actions\Accompaniments\Goals\RecordGoalObservation;
use App\Actions\Accompaniments\Goals\ReviewStudentGoal;
use App\Actions\Accompaniments\Goals\SaveStudentGoal;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\Accompaniment;
use App\Models\GoalArea;
use App\Models\GoalAutonomyLevel;
use App\Models\GoalIndicatorType;
use App\Models\GoalPerformance;
use App\Models\GoalReviewDecision;
use App\Models\GoalScaleLevel;
use App\Models\GoalStatus;
use App\Models\Student;
use App\Models\StudentGoal;
use App\Models\StudentGoalObservation;
use App\Models\User;
use App\Services\Accompaniment\GoalSuggestions;
use App\Services\Accompaniment\MeasureGoalLinks;
use App\Services\Accompaniment\PedagogicalResourceLinks;
use App\Services\Accompaniment\StudentGoalReader;
use App\Services\Audit\AuditLog;
use App\Support\Accompaniment\StudentAccess;
use App\Support\Accompaniment\StudentGoalRules;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «Acompanhamento → Objetivos» (E13, contributo 1, decisão 3; EE10, EE11): os objetivos
 * individuais dos alunos que o utilizador acompanha hoje, as suas observações datadas e
 * as revisões.
 *
 * AUTORIZAÇÃO NO SERVIDOR, ANTES DA VALIDAÇÃO: StudentGoalPolicy responde 404 a quem não
 * acompanha hoje o aluno (a validação só corre depois, para que um 422 nunca confirme que
 * um objetivo existe). Escrever exige, além disso, que a âncora do objetivo esteja em
 * vigor.
 *
 * O TÍTULO DAS PÁGINAS É GENÉRICO: nem o nome do aluno nem o texto do objetivo vão para o
 * título (partilhado com o histórico do navegador). Nada daqui entra em emails,
 * notificações, pesquisa global ou IA.
 */
class StudentGoalController extends Controller
{
    use RefusesDuringImpersonation;

    public function __construct(
        protected StudentGoalReader $reader,
        protected GoalSuggestions $suggestions,
        protected StudentAccess $access,
        protected CurrentOrganization $currentOrganization,
        protected PedagogicalResourceLinks $links,
        protected AuditLog $audit,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->user($request);
        $status = GoalStatus::tryFrom((string) $request->query('estado', ''));
        $studentUlid = is_string($request->query('aluno')) && $request->query('aluno') !== '' ? (string) $request->query('aluno') : null;

        $list = $this->reader->listFor($user, $studentUlid, $status);

        return Inertia::render('accompaniment/Goals', [
            'goals' => $list['rows'],
            'truncated' => $list['truncated'],
            'toReview' => $list['toReview'],
            'students' => $list['students'],
            'filters' => ['student' => $studentUlid, 'status' => $status?->value],
            'statuses' => GoalStatus::options(),
            'area' => $this->area($user),
        ]);
    }

    public function create(Request $request, Student $student): Response
    {
        Gate::authorize('create', [StudentGoal::class, $student]);

        $user = $this->user($request);
        $student->loadMissing('identity');
        $area = GoalArea::tryFrom((string) $request->query('area', ''));
        $query = mb_substr(trim((string) $request->query('q', '')), 0, 100);

        return Inertia::render('accompaniment/GoalForm', [
            'mode' => 'create',
            'student' => ['ulid' => $student->ulid, 'identification' => $student->identificationLabel()],
            'goal' => null,
            'suggestions' => $this->suggestions->for($area, $query),
            'suggestionFilters' => ['area' => $area?->value, 'q' => $query],
            'responsibles' => $this->reader->possibleResponsibles($student, $user),
            'defaults' => ['responsibles' => [(int) $user->getKey()], 'starts_on' => Accompaniment::tenantToday()->toDateString()],
            'options' => $this->formOptions(),
            'area' => $this->area($user),
        ]);
    }

    public function store(Request $request, Student $student, SaveStudentGoal $save): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        Gate::authorize('create', [StudentGoal::class, $student]);

        $user = $this->user($request);
        $anchor = $this->access->currentAccompaniment($user, $student);
        abort_if($anchor === null, 404);

        $data = StudentGoalRules::goal($request);
        $resources = $this->resourceUlids($data);
        // Os recursos validam-se ANTES de gravar: um 422 nunca deixa um objetivo meio gravado.
        $this->links->assertLinkableToGoal($user, $resources);

        $goal = DB::transaction(function () use ($save, $student, $anchor, $user, $data, $resources): StudentGoal {
            $goal = $save->create($student, $anchor, $user, $data);
            $this->auditResources($goal, $user, $this->links->syncGoal($goal, $user, $resources));

            return $goal;
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Objetivo criado.']);

        return redirect()->route('accompaniment.goals.show', $goal->ulid);
    }

    public function show(Request $request, StudentGoal $studentGoal, MeasureGoalLinks $measures): Response
    {
        Gate::authorize('view', $studentGoal);

        $user = $this->user($request);
        $goal = $this->reader->one($studentGoal, $user);
        // Os recursos referidos (EE17): título, tipo e ligação — só a quem lê o objetivo por inteiro.
        $goal['resources'] = $goal['full'] ? $this->links->forGoal($studentGoal, $user) : [];
        // As medidas que servem este objetivo (EE06): também só a quem o lê por inteiro.
        $goal['measures'] = $goal['full'] ? $measures->measuresFor($studentGoal, $user) : [];

        return Inertia::render('accompaniment/Goal', [
            'goal' => $goal,
            'student' => ['ulid' => $studentGoal->student->ulid, 'identification' => $studentGoal->student->identificationLabel()],
            'options' => $this->formOptions(),
            'today' => Accompaniment::tenantToday()->toDateString(),
            'area' => $this->area($user),
            // Continuidade (§10.19): de onde veio, onde continua, e se se pode continuar.
            'continuity' => $this->continuityOf($studentGoal, $user),
            // «Ao longo do tempo» (EE11): o objetivo anterior, só a quem já o lê por inteiro.
            'previousInTime' => $this->reader->previousInTime($studentGoal, $user),
        ]);
    }

    /**
     * @return array{from: array{ulid: string, href: string}|null, continued_in: array{ulid: string, href: string}|null, can_continue: bool}
     */
    private function continuityOf(StudentGoal $goal, User $user): array
    {
        $from = $goal->continued_from_goal_id === null ? null : $goal->continuedFrom()->first(['id', 'ulid']);
        $continuedIn = $goal->continuations()->orderByDesc('id')->first(['id', 'ulid']);

        return [
            'from' => $from === null ? null : ['ulid' => $from->ulid, 'href' => route('accompaniment.goals.show', $from->ulid)],
            'continued_in' => $continuedIn === null ? null : ['ulid' => $continuedIn->ulid, 'href' => route('accompaniment.goals.show', $continuedIn->ulid)],
            'can_continue' => $continuedIn === null && Gate::forUser($user)->allows('continue', $goal),
        ];
    }

    public function edit(Request $request, StudentGoal $studentGoal): Response
    {
        Gate::authorize('write', $studentGoal);

        $user = $this->user($request);
        $goal = $this->reader->one($studentGoal, $user);
        $goal['resources'] = $this->links->forGoal($studentGoal, $user);

        return Inertia::render('accompaniment/GoalForm', [
            'mode' => 'edit',
            'student' => ['ulid' => $studentGoal->student->ulid, 'identification' => $studentGoal->student->identificationLabel()],
            'goal' => $goal,
            'suggestions' => [],
            'suggestionFilters' => ['area' => null, 'q' => ''],
            'responsibles' => $this->withCurrentResponsibles($this->reader->possibleResponsibles($studentGoal->student, $user), $studentGoal, $user),
            'defaults' => ['responsibles' => $goal['responsible_ids'], 'starts_on' => $goal['starts_on']],
            'options' => $this->formOptions(),
            'area' => $this->area($user),
        ]);
    }

    public function update(Request $request, StudentGoal $studentGoal, SaveStudentGoal $save): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        Gate::authorize('write', $studentGoal);

        $data = StudentGoalRules::goal($request, $studentGoal);
        $user = $this->user($request);
        $resources = $this->resourceUlids($data);
        $this->links->assertLinkableToGoal($user, $resources, $studentGoal);

        DB::transaction(function () use ($save, $studentGoal, $user, $data, $resources): void {
            $save->update($studentGoal, $user, $data);
            $this->auditResources($studentGoal, $user, $this->links->syncGoal($studentGoal, $user, $resources));
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Objetivo atualizado.']);

        return redirect()->route('accompaniment.goals.show', $studentGoal->ulid);
    }

    public function changeStatus(Request $request, StudentGoal $studentGoal, ChangeStudentGoalStatus $change): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        Gate::authorize('write', $studentGoal);

        $validated = $request->validate([
            'status' => ['required', Rule::enum(GoalStatus::class)],
            'status_changed_on' => ['nullable', 'date', 'before_or_equal:'.Accompaniment::tenantToday()->toDateString()],
        ]);

        $change->change(
            $studentGoal,
            $this->user($request),
            GoalStatus::from($validated['status']),
            (string) (($validated['status_changed_on'] ?? null) ?: Accompaniment::tenantToday()->toDateString()),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Estado do objetivo atualizado.']);

        return back();
    }

    public function review(Request $request, StudentGoal $studentGoal, ReviewStudentGoal $review): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        Gate::authorize('write', $studentGoal);

        $validated = $request->validate([
            'decision' => ['required', Rule::enum(GoalReviewDecision::class)],
            'grounds' => ['nullable', 'string', 'max:'.StudentGoalRules::TEXT_MAX],
            'decided_on' => ['nullable', 'date', 'before_or_equal:'.Accompaniment::tenantToday()->toDateString()],
        ]);

        $review->review(
            $studentGoal,
            $this->user($request),
            GoalReviewDecision::from($validated['decision']),
            $validated['grounds'] ?? null,
            (string) (($validated['decided_on'] ?? null) ?: Accompaniment::tenantToday()->toDateString()),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Revisão registada. O estado do objetivo não mudou.']);

        return back();
    }

    public function storeObservation(Request $request, StudentGoal $studentGoal, RecordGoalObservation $record): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        Gate::authorize('write', $studentGoal);

        $data = StudentGoalRules::observation($request, $studentGoal);
        $record->record($studentGoal, $this->user($request), $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Observação registada.']);

        return back();
    }

    public function destroyObservation(Request $request, StudentGoal $studentGoal, StudentGoalObservation $studentGoalObservation, RecordGoalObservation $record): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        Gate::authorize('write', $studentGoal);

        $user = $this->user($request);

        // A observação tem de ser deste objetivo e de quem a anula: outra é como se não existisse.
        abort_if((int) $studentGoalObservation->student_goal_id !== (int) $studentGoal->getKey(), 404);
        abort_if((int) $studentGoalObservation->created_by !== (int) $user->getKey(), 404);

        $record->remove($studentGoal, $studentGoalObservation, $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Observação anulada.']);

        return back();
    }

    /**
     * Os recursos pedidos (`null` = o pedido não os trouxe: não se mexe).
     *
     * @param  array<string, mixed>  $data
     * @return list<string>|null
     */
    private function resourceUlids(array $data): ?array
    {
        return array_key_exists('resources', $data)
            ? array_values(array_unique(array_map('strval', (array) $data['resources'])))
            : null;
    }

    /**
     * @param  array{added: int, removed: int}  $change
     */
    private function auditResources(StudentGoal $goal, User $user, array $change): void
    {
        if ($change['added'] === 0 && $change['removed'] === 0) {
            return;
        }

        $this->audit->record('student_goal.resources_changed', $goal, $user, __('Recursos referidos no objetivo alterados.'), $change);
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(): array
    {
        return [
            'areas' => GoalArea::options(),
            'indicators' => GoalIndicatorType::options(),
            'statuses' => GoalStatus::options(),
            'scaleLevels' => GoalScaleLevel::options(),
            'autonomyLevels' => GoalAutonomyLevel::options(),
            'performances' => GoalPerformance::options(),
            'decisions' => GoalReviewDecision::options(),
        ];
    }

    /**
     * Na edição, os responsáveis já escolhidos continuam visíveis mesmo que já não
     * acompanhem o aluno (podem ser mantidos ou retirados, nunca acrescentados de novo).
     *
     * @param  list<array{id: int, name: string}>  $possible
     * @return list<array{id: int, name: string}>
     */
    private function withCurrentResponsibles(array $possible, StudentGoal $goal, User $viewer): array
    {
        $known = array_column($possible, 'id');

        foreach ($goal->responsibles as $responsible) {
            if (! in_array((int) $responsible->getKey(), $known, true)) {
                $possible[] = ['id' => (int) $responsible->getKey(), 'name' => (int) $responsible->getKey() === (int) $viewer->getKey() ? (string) $viewer->name : $responsible->name];
            }
        }

        return $possible;
    }

    /**
     * @return array{organization: bool}
     */
    private function area(User $user): array
    {
        return [
            'organization' => Gate::forUser($user)->allows('viewOrganizationAssignments', [Accompaniment::class, $this->currentOrganization->get()]),
        ];
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
