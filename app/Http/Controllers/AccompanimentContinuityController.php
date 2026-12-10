<?php

namespace App\Http\Controllers;

use App\Actions\Accompaniments\DecideMeasureTransition;
use App\Actions\Accompaniments\Goals\ContinueStudentGoal;
use App\Actions\Accompaniments\ReassignAccompaniment;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\Accompaniment;
use App\Models\Intervention;
use App\Models\InterventionAdequacy;
use App\Models\InterventionDecision;
use App\Models\InterventionImplementation;
use App\Models\Student;
use App\Models\StudentGoal;
use App\Models\User;
use App\Services\Accompaniment\ReassignableSupports;
use App\Support\Accompaniment\MeasureTransition;
use App\Support\Accompaniment\StudentAccess;
use App\Support\Accompaniment\StudentMeasureAccess;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * CONTINUIDADE PEDAGÓGICA (E13, EE19; docs/domain-model.md §10.19) — os três gestos
 * expressos que o painel «Continuidade» e a gestão das atribuições oferecem. Nenhum corre
 * sozinho; nenhum abre leitura nova.
 *
 *  - DECIDIR UMA MEDIDA ANTERIOR (manter, ajustar, terminar): quem acompanha hoje o aluno,
 *    numa medida aberta de um acompanhamento terminado (StudentMeasureAccess — 404 aos
 *    outros). A revisão de sempre, com uma decisão.
 *  - CONTINUAR UM OBJETIVO: quem acompanha hoje o aluno, num objetivo da história cujo texto
 *    lê (StudentGoalPolicy::continue). Cria um objetivo novo; o original não muda.
 *  - REATRIBUIR: o responsável de uma instituição (AccompanimentPolicy::reassign — 404 aos
 *    outros). Termina e cria numa transação; nada privado passa.
 *
 * SEM TEXTO FORA DO SÍTIO: a auditoria leva ids e códigos; nada vai para emails,
 * notificações, pesquisa, títulos de página nem IA.
 */
class AccompanimentContinuityController extends Controller
{
    use RefusesDuringImpersonation;

    public function __construct(
        protected CurrentOrganization $currentOrganization,
        protected StudentAccess $access,
        protected StudentMeasureAccess $measureAccess,
    ) {}

    public function decideMeasure(Request $request, Intervention $intervention, DecideMeasureTransition $decide): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);

        $user = $this->user($request);
        abort_unless($intervention->isStudentAnchored() && $this->measureAccess->mayDecideTransition($user, $intervention), 404);

        /** @var Student $student */
        $student = $intervention->student;
        $current = $this->access->currentAccompaniment($user, $student);
        abort_if($current === null, 404);

        $validated = $request->validate([
            'decision' => ['required', Rule::in(array_map(fn (InterventionDecision $decision): string => $decision->value, MeasureTransition::DECISIONS))],
            'implementation' => ['nullable', Rule::enum(InterventionImplementation::class)],
            'adequacy' => ['nullable', Rule::enum(InterventionAdequacy::class)],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $review = $decide->decide($intervention, $current, $user, $validated);

        Inertia::flash('toast', ['type' => 'success', 'message' => $review->decision === InterventionDecision::Cease
            ? __('Decisão registada: a medida fica na história.')
            : __('Decisão registada: a medida continua neste acompanhamento.')]);

        return back();
    }

    public function continueGoal(Request $request, StudentGoal $studentGoal, ContinueStudentGoal $continue): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);

        $user = $this->user($request);
        Gate::forUser($user)->authorize('continue', $studentGoal);

        /** @var Student $student */
        $student = $studentGoal->student;
        $anchor = $this->access->currentAccompaniment($user, $student);
        abort_if($anchor === null, 404);

        [$goal, $created] = $continue->continue($studentGoal, $anchor, $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => $created
            ? __('Objetivo continuado neste acompanhamento. O original fica como história, com as observações.')
            : __('Este objetivo já tinha sido continuado.')]);

        return redirect()->route('accompaniment.goals.show', $goal->ulid);
    }

    public function editReassignment(Request $request, Accompaniment $accompaniment, ReassignableSupports $supports): Response
    {
        Gate::authorize('reassign', $accompaniment);

        $organization = $this->currentOrganization->get();
        $accompaniment->loadMissing(['student.identity', 'professional:id,name']);

        return Inertia::render('accompaniment/Reassign', [
            // O que o responsável já lê na lista das atribuições — e nada do conteúdo.
            'accompaniment' => [
                'ulid' => $accompaniment->ulid,
                'professional' => $accompaniment->professional->name,
                'identification' => $accompaniment->student->identificationLabel(),
                'responsibility_label' => $accompaniment->responsibility->label(),
                'starts_on' => $accompaniment->starts_on->toDateString(),
                'ends_on' => $accompaniment->ends_on?->toDateString(),
            ],
            'members' => $organization->members()
                ->whereKeyNot($accompaniment->user_id)
                ->orderBy('name')
                ->get(['users.id', 'users.name'])
                ->map(fn (User $member): array => ['id' => (int) $member->getKey(), 'name' => $member->name])
                ->values()
                ->all(),
            // Os apoios do aluno com o profissional que sai, para escolher os que passam (§10.19):
            // modalidade, dia e horas — nunca a designação, o local nem os outros alunos.
            'supports' => $supports->present($accompaniment, $organization->today()),
            'today' => $organization->today()->toDateString(),
            'area' => ['organization' => true],
        ]);
    }

    public function reassign(Request $request, Accompaniment $accompaniment, ReassignAccompaniment $reassign): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);

        Gate::authorize('reassign', $accompaniment);

        $organization = $this->currentOrganization->get();

        $validated = $request->validate([
            'professional_id' => ['required', 'integer'],
            'starts_on' => ['required', 'date'],
            'supports' => ['sometimes', 'array', 'max:50'],
            'supports.*' => ['string', 'size:26', 'distinct'],
        ]);

        $professional = $organization->members()->whereKey((int) $validated['professional_id'])->first();

        if (! $professional instanceof User) {
            return back()->withErrors(['professional_id' => __('Escolha um membro da organização.')]);
        }

        /** @var list<string> $supportUlids */
        $supportUlids = array_values($validated['supports'] ?? []);

        $reassign->reassign($organization, $accompaniment, $professional, $this->user($request), (string) $validated['starts_on'], $supportUlids);

        $moved = count($supportUlids);
        Inertia::flash('toast', ['type' => 'success', 'message' => match (true) {
            $moved === 0 => __('Acompanhamento reatribuído.'),
            $moved === 1 => __('Acompanhamento reatribuído. 1 apoio fica por agendar pelo novo profissional.'),
            default => __('Acompanhamento reatribuído. :count apoios ficam por agendar pelo novo profissional.', ['count' => $moved]),
        }]);

        return redirect()->route('accompaniment.organization');
    }

    protected function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
