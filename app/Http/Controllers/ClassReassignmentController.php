<?php

namespace App\Http\Controllers;

use App\Actions\Organizations\AssignClassTeacher;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\ClassTeachingPeriod;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Classes\ClassTeachingHistory;
use App\Support\Organizations\MembershipException;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ClassReassignmentController extends Controller
{
    use RefusesDuringImpersonation;

    public function __construct(
        protected CurrentOrganization $currentOrganization,
        protected AssignClassTeacher $assignClassTeacher,
        protected ClassTeachingHistory $teachingHistory,
    ) {}

    public function index(): Response
    {
        $organization = $this->currentOrganization->get();

        Gate::authorize('viewReassignments', $organization);

        // Já filtradas pela organização (filtro global): é a partir delas, e só delas, que o
        // histórico é lido.
        $classes = SchoolClass::query()
            ->inSchool()
            ->needingReassignment()
            ->with(['subject', 'academicYear'])
            ->get();

        // QUEM LECIONAVA ANTES vem do histórico da responsabilidade
        // (`class_teaching_periods`), que a ligação apagada deixa atrás de si — nunca de
        // eventos de auditoria. Só o nome e a data, e só ao responsável, que é quem abre esta
        // página; uma turma que ficou sem professor antes de o histórico existir não mostra
        // nada. É uma leitura informativa: não dá nem tira acesso a ninguém.
        $previous = $this->teachingHistory->lastTeachersOf($classes->modelKeys());
        // O histórico fica completo enquanto a turma existir: além de quem a lecionou por
        // último, o responsável vê todos os períodos, por ordem.
        $timelines = $this->teachingHistory->timelinesOf($classes->modelKeys(), $organization->timezone);

        return Inertia::render('classes/reassignment/Index', [
            'classes' => $classes->map(fn (SchoolClass $class): array => [
                'ulid' => $class->ulid,
                'label' => $class->label,
                'subject' => $class->subject?->name,
                'academic_year' => $class->academicYear->label,
                'previous_teachers' => array_map(fn (ClassTeachingPeriod $period): array => [
                    // Uma conta encerrada e anonimizada já não identifica ninguém: sem nome.
                    'name' => $period->user !== null && $period->user->anonymized_at === null
                        ? $period->user->name
                        : null,
                    'until' => $period->ended_at?->copy()->setTimezone($organization->timezone)->toDateString(),
                ], $previous[(int) $class->getKey()] ?? []),
                'history' => $timelines[(int) $class->getKey()] ?? [],
            ]),
            'members' => $organization->members()->get()->map(fn (User $member): array => [
                'id' => $member->getKey(),
                'name' => $member->name,
                'email' => $member->email,
            ]),
        ]);
    }

    public function assign(Request $request, SchoolClass $class): RedirectResponse
    {
        Gate::authorize('assignTeacher', $class);
        $this->refuseDuringImpersonation($request);

        $validated = $request->validate(['member' => ['required', 'integer']]);
        $organization = $this->currentOrganization->get();
        $target = $organization->members()->whereKey((int) $validated['member'])->firstOrFail();

        try {
            $this->assignClassTeacher->assign($class, $target);
        } catch (MembershipException $exception) {
            return back()->withErrors(['member' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Turma reatribuída.')]);

        return back();
    }
}
