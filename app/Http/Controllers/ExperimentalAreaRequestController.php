<?php

namespace App\Http\Controllers;

use App\Actions\ExperimentalAreas\ActivateExperimentalArea;
use App\Actions\ExperimentalAreas\RequestExperimentalAreaAccess;
use App\Actions\ExperimentalAreas\WithdrawExperimentalAccessRequest;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\User;
use App\Support\ExperimentalAreas\ExperimentalArea;
use App\Support\ExperimentalAreas\ExperimentalAreaActivation;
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
 * A adesão a uma área experimental, do lado do professor: um ecrã com o resumo das condições, a
 * caixa de aceitação (nunca pré-selecionada) e o estado. Em `request` o professor PEDE (a plataforma
 * decide); em `self_service` ATIVA, e a área fica disponível de imediato.
 *
 * O ecrã existe com a área em `request` ou `self_service`, ou para quem já tem história com ela
 * (pedido, aceitação, concessão) ou o viu aberto nesta sessão, mesmo desligada; aderir só com a
 * adesão aberta. Com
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
        if (self::joinable($experimentalArea)) {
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

        // Passou à ativação pelo próprio com o ecrã aberto: volta ao ecrã, que já oferece «Ativar».
        if ($experimentalArea->activation() !== ExperimentalArea::REQUEST) {
            Inertia::flash('toast', ['type' => 'info', 'message' => __('Já pode ativar a área sem esperar por um pedido. Leia as condições e ative.')]);

            return redirect()->route('experimental-areas.request.show', $area);
        }

        $this->validateSeenConditions($request, $experimentalArea, __('Para pedir o acesso, é preciso aceitar as condições da experimentação.'));

        $requestAccess->handle($organization, $this->actor($request), $experimentalArea);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Pedido enviado. A resposta aparece nesta página e em Configurações › Plano.')]);

        return redirect()->route('experimental-areas.request.show', $area);
    }

    /**
     * A ativação autónoma (área em `self_service`): aceitar as condições e ativar, num só passo e numa
     * só transação (`ActivateExperimentalArea`). Idempotente: um duplo clique leva ao mesmo sítio. Com
     * a adesão fechada entretanto, ou de volta ao modo `request`, volta ao ecrã, que o diz. Numa
     * sessão de suporte técnico ninguém ativa nem aceita condições em nome do professor.
     */
    public function activate(Request $request, string $area, ActivateExperimentalArea $activate): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        $experimentalArea = ExperimentalAreaPages::forSlug($area);
        abort_if($experimentalArea === null || ! $this->mayView($request, $experimentalArea), 404);

        $organization = $this->currentOrganization->get();
        $window = ExperimentalAreaRequestState::window($experimentalArea, $organization->timezone);

        if ($window !== ExperimentalAreaRequestState::OPEN || $experimentalArea->activation() !== ExperimentalArea::SELF_SERVICE) {
            Inertia::flash('toast', ['type' => 'info', 'message' => match (true) {
                $window === ExperimentalAreaRequestState::ENDED => __('A experimentação terminou. A área não foi ativada.'),
                $window === ExperimentalAreaRequestState::OPEN => __('A ativação deu lugar ao pedido de acesso. Leia as condições e peça o acesso.'),
                default => __('A adesão a esta área fechou entretanto. A área não foi ativada.'),
            }]);

            return redirect()->route('experimental-areas.request.show', $area);
        }

        $this->validateSeenConditions($request, $experimentalArea, __('Para ativar, é preciso aceitar as condições da experimentação.'));

        $grant = $activate->handle($organization, $this->actor($request), $experimentalArea);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('A área está ativa até :until. Pode começar pelo primeiro aluno.', [
            'until' => ExperimentalAreaRequestState::date($grant->expires_at, $organization->timezone),
        ])]);

        return redirect()->to(ExperimentalAreaPages::startUrl($experimentalArea));
    }

    /**
     * A caixa marcada e a versão (e a data de fim) que a pessoa teve à vista: se entretanto mudou,
     * mostra-se a nova em vez de registar uma aceitação de um texto que não leu.
     */
    private function validateSeenConditions(Request $request, ExperimentalArea $area, string $acceptMessage): void
    {
        $request->validate(['accept' => ['accepted'], 'version' => ['nullable', 'string', 'max:100'], 'until' => ['nullable', 'string', 'max:10']], [
            'accept.accepted' => $acceptMessage,
        ]);

        $until = ExperimentalAreaConditions::until($area, $this->currentOrganization->get()->timezone);

        if ($request->string('version')->value() !== ExperimentalAreaConditions::version($area)
            || ($request->filled('until') ? $request->string('until')->value() : null) !== $until) {
            throw ValidationException::withMessages(['accept' => __('As condições mudaram entretanto. Leia a versão atual.')]);
        }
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
        // Só se promete voltar a aderir com a adesão aberta e uma conta que pode aderir (não a
        // encerrar, não suspensa, não bloqueada).
        $open = ExperimentalAreaRequestState::window($experimentalArea, $timezone) === ExperimentalAreaRequestState::OPEN
            && app(ExperimentalAreaActivation::class)->status($this->currentOrganization->get(), $this->actor($request), $experimentalArea) === ExperimentalAreaActivation::AVAILABLE;
        // Em ativação pelo próprio já não se pede: diz-se que pode ativar.
        Inertia::flash('toast', ['type' => 'success', 'message' => match (true) {
            $open && $experimentalArea->activation() === ExperimentalArea::SELF_SERVICE => __('Pedido retirado. Pode ativar o acesso quando quiser.'),
            $open => __('Pedido retirado. Pode voltar a pedir quando quiser.'),
            default => __('Pedido retirado.'),
        }]);

        // De volta ao ecrã de onde se retirou (o do pedido ou Configurações › Plano).
        return back(fallback: route('experimental-areas.request.show', $area));
    }

    /** Se a área aceita adesões neste modo: pedir (`request`) ou ativar (`self_service`). */
    private static function joinable(ExperimentalArea $area): bool
    {
        return in_array($area->activation(), [ExperimentalArea::REQUEST, ExperimentalArea::SELF_SERVICE], true);
    }

    /**
     * Quem vê o ecrã: com a área em `request` ou `self_service`, todos; desligada, só quem tem
     * história com ela (pedido, aceitação, concessão), para ver em que
     * ponto ficou, ou quem o viu aberto nesta sessão. Para os outros a área não existe (404).
     */
    private function mayView(Request $request, ExperimentalArea $area): bool
    {
        return self::joinable($area)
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
