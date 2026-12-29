<?php

namespace App\Http\Controllers;

use App\Actions\ExperimentalAreas\RequestExperimentalAreaAccess;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\User;
use App\Support\ExperimentalAreas\ExperimentalArea;
use App\Support\ExperimentalAreas\ExperimentalAreaConditions;
use App\Support\ExperimentalAreas\ExperimentalAreaPages;
use App\Support\ExperimentalAreas\ExperimentalAreaRequestState;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * O pedido de acesso a uma área experimental, do lado do professor: um ecrã com o resumo das
 * condições, a caixa de aceitação (nunca pré-selecionada) e o estado do pedido.
 *
 * O ecrã existe com a área ligada, ou para quem já tem história com ela (pedido, aceitação,
 * concessão), mesmo desligada; pedir só com `request`. Para os outros responde 404. Fora do
 * portão `module:` — é por aqui que se chega à área. Numa sessão de suporte técnico ninguém pede nem
 * aceita condições em nome do professor.
 */
class ExperimentalAreaRequestController extends Controller
{
    use RefusesDuringImpersonation;

    public function __construct(private CurrentOrganization $currentOrganization) {}

    public function show(Request $request, string $area, ExperimentalAreaRequestState $state): Response
    {
        $experimentalArea = ExperimentalAreaPages::forSlug($area);
        $organization = $this->currentOrganization->get();

        // Com a área em `request`, para todos; noutro modo (desligada ou, por agora, `self_service`), só
        // para quem tem história com ela, para ver em que ponto ficou. Pedir continua a exigir `request`
        // (`canRequest` e o `store`).
        abort_if($experimentalArea === null || ($experimentalArea->activation() !== ExperimentalArea::REQUEST
            && ! ExperimentalAreaRequestState::hasHistory($organization, $this->actor($request), $experimentalArea)), 404);

        return Inertia::render('experimental-areas/Request', [
            'area' => $state->for($organization, $this->actor($request), $experimentalArea),
            'conditions' => ExperimentalAreaConditions::summary($experimentalArea, $organization->timezone),
            'supportSession' => $request->session()->has('impersonator_id'),
        ]);
    }

    public function store(Request $request, string $area, RequestExperimentalAreaAccess $requestAccess): RedirectResponse
    {
        $experimentalArea = $this->area($area);
        $this->refuseDuringImpersonation($request);

        $request->validate(['accept' => ['accepted'], 'version' => ['nullable', 'string', 'max:100'], 'until' => ['nullable', 'string', 'max:10']], [
            'accept.accepted' => __('Para pedir o acesso, é preciso aceitar as condições da experimentação.'),
        ]);

        // Regista-se a versão (e a data de fim) que a pessoa teve à vista: se entretanto mudou, mostra-se a nova.
        $until = ExperimentalAreaConditions::until($experimentalArea, $this->currentOrganization->get()->timezone);

        if ($request->string('version')->value() !== ExperimentalAreaConditions::version($experimentalArea)
            || ($request->filled('until') ? $request->string('until')->value() : null) !== $until) {
            throw ValidationException::withMessages(['accept' => __('As condições mudaram entretanto. Leia a versão atual.')]);
        }

        $requestAccess->handle($this->currentOrganization->get(), $this->actor($request), $experimentalArea);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Pedido enviado. A resposta aparece nesta página.')]);

        return redirect()->route('experimental-areas.request.show', $area);
    }

    private function area(string $slug): ExperimentalArea
    {
        $area = ExperimentalAreaPages::forSlug($slug);
        abort_if($area === null || $area->activation() !== ExperimentalArea::REQUEST, 404);

        return $area;
    }

    private function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
