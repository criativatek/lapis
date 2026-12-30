<?php

namespace App\Http\Controllers;

use App\Actions\ExperimentalAreas\RequestExperimentalAreaAccess;
use App\Actions\ExperimentalAreas\WithdrawExperimentalAccessRequest;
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
 * O ecrã existe com a área em `request`, ou para quem já tem história com ela (pedido, aceitação,
 * concessão) ou o viu aberto nesta sessão, mesmo desligada; pedir só com os pedidos abertos. Com
 * os pedidos fechados ou depois do fim, o envio volta ao ecrã, que o diz. Para os outros responde
 * 404. Fora do portão `module:` — é por aqui que se chega à área. Numa sessão de suporte técnico
 * ninguém pede nem aceita condições em nome do professor.
 */
class ExperimentalAreaRequestController extends Controller
{
    use RefusesDuringImpersonation;

    /** A marca, na sessão, de quem (a pessoa nesta organização) viu o ecrã com os pedidos abertos, por área. */
    private const SEEN = 'experimental_areas.request_seen';

    public function __construct(private CurrentOrganization $currentOrganization) {}

    public function show(Request $request, string $area, ExperimentalAreaRequestState $state): Response
    {
        $experimentalArea = ExperimentalAreaPages::forSlug($area);
        abort_if($experimentalArea === null || ! $this->mayView($request, $experimentalArea), 404);

        // Quem viu o ecrã com os pedidos abertos continua a vê-lo nesta sessão, mesmo que entretanto
        // fechem: recarregar diz que fecharam, em vez de «Página não encontrada».
        if ($experimentalArea->activation() === ExperimentalArea::REQUEST) {
            $request->session()->put(self::SEEN.'.'.$experimentalArea->key(), $this->seenMark($request));
        }

        $organization = $this->currentOrganization->get();
        $areaState = $state->for($organization, $this->actor($request), $experimentalArea);

        return Inertia::render('experimental-areas/Request', [
            'area' => $areaState,
            // O resumo só serve o formulário, que só existe com os pedidos abertos. Fechados (ou depois
            // do fim) não se envia: quem tem história lê as condições que aceitou na página delas.
            'conditions' => $areaState['requestWindow'] === ExperimentalAreaRequestState::OPEN
                ? ExperimentalAreaConditions::summary($experimentalArea, $organization->timezone)
                : null,
            'supportSession' => $request->session()->has('impersonator_id'),
            // A adesão recomenda (não exige) a autenticação de dois fatores.
            'twoFactorEnabled' => $this->actor($request)->hasEnabledTwoFactorAuthentication(),
        ]);
    }

    public function store(Request $request, string $area, RequestExperimentalAreaAccess $requestAccess): RedirectResponse
    {
        // Primeiro a sessão de suporte: ninguém pede nem aceita condições em nome do professor, seja
        // qual for a área do endereço.
        $this->refuseDuringImpersonation($request);
        $experimentalArea = ExperimentalAreaPages::forSlug($area);
        abort_if($experimentalArea === null || ! $this->mayView($request, $experimentalArea), 404);

        $organization = $this->currentOrganization->get();
        $window = ExperimentalAreaRequestState::window($experimentalArea, $organization->timezone);

        // Os pedidos fecharam (ou a experimentação terminou) com o ecrã aberto: volta-se ao ecrã, que
        // já o diz, sem pedido nem aceitação — e não a um «Página não encontrada».
        if ($window !== ExperimentalAreaRequestState::OPEN) {
            Inertia::flash('toast', ['type' => 'info', 'message' => $window === ExperimentalAreaRequestState::ENDED
                ? __('A experimentação terminou. O pedido não foi enviado.')
                : __('Os pedidos de acesso fecharam entretanto. O pedido não foi enviado.')]);

            return redirect()->route('experimental-areas.request.show', $area);
        }

        $request->validate(['accept' => ['accepted'], 'version' => ['nullable', 'string', 'max:100'], 'until' => ['nullable', 'string', 'max:10']], [
            'accept.accepted' => __('Para pedir o acesso, é preciso aceitar as condições da experimentação.'),
        ]);

        // Regista-se a versão (e a data de fim) que a pessoa teve à vista: se entretanto mudou, mostra-se a nova.
        $until = ExperimentalAreaConditions::until($experimentalArea, $organization->timezone);

        if ($request->string('version')->value() !== ExperimentalAreaConditions::version($experimentalArea)
            || ($request->filled('until') ? $request->string('until')->value() : null) !== $until) {
            throw ValidationException::withMessages(['accept' => __('As condições mudaram entretanto. Leia a versão atual.')]);
        }

        $requestAccess->handle($organization, $this->actor($request), $experimentalArea);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Pedido enviado. A resposta aparece nesta página e em Configurações › Plano.')]);

        return redirect()->route('experimental-areas.request.show', $area);
    }

    /**
     * Retirar o PRÓPRIO pedido pendente (confirmação simples no ecrã). Em qualquer modo e momento —
     * retirar nunca dá acesso a nada. Numa sessão de suporte técnico, ninguém o retira em nome do
     * professor.
     */
    public function destroy(Request $request, string $area, WithdrawExperimentalAccessRequest $withdraw): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        $experimentalArea = ExperimentalAreaPages::forSlug($area);
        abort_if($experimentalArea === null || ! $this->mayView($request, $experimentalArea), 404);

        $withdraw->handle($this->currentOrganization->get(), $this->actor($request), $experimentalArea);
        $timezone = $this->currentOrganization->get()->timezone;
        Inertia::flash('toast', ['type' => 'success', 'message' => ExperimentalAreaRequestState::window($experimentalArea, $timezone) === ExperimentalAreaRequestState::OPEN
            ? __('Pedido retirado. Pode voltar a pedir quando quiser.')
            : __('Pedido retirado.')]);

        // De volta ao ecrã de onde se retirou (o do pedido ou Configurações › Plano).
        return back(fallback: route('experimental-areas.request.show', $area));
    }

    /**
     * Quem vê o ecrã: com a área em `request`, todos; noutro modo (desligada ou, por agora,
     * `self_service`), só quem tem história com ela (pedido, aceitação, concessão), para ver em que
     * ponto ficou, ou quem o viu aberto nesta sessão. Para os outros a área não existe (404).
     */
    private function mayView(Request $request, ExperimentalArea $area): bool
    {
        return $area->activation() === ExperimentalArea::REQUEST
            || $request->session()->get(self::SEEN.'.'.$area->key()) === $this->seenMark($request)
            || ExperimentalAreaRequestState::hasHistory($this->currentOrganization->get(), $this->actor($request), $area);
    }

    /** A pessoa E a organização em que viu o ecrã: mudar de organização não leva a marca consigo. */
    private function seenMark(Request $request): string
    {
        return $this->actor($request)->getKey().':'.$this->currentOrganization->get()->getKey();
    }

    private function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
