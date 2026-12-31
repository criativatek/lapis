<?php

namespace App\Http\Controllers;

use App\Actions\Legal\RecordLegalAcceptance;
use App\Http\Middleware\RequireCurrentLegalAcceptance;
use App\Models\LegalAcceptance;
use App\Models\User;
use App\Support\Legal\LegalDocuments;
use App\Support\Legal\TransversalAcceptance;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

/**
 * O ecrã «Atualizámos as condições de utilização do LÁPISPRO», para quem já tinha conta: a mesma caixa única do
 * registo e «Aceitar e continuar». Quem não quer aceitar agora continua a consultar e exportar os seus dados, ou pede
 * o encerramento da conta (RequireCurrentLegalAcceptance). Numa sessão de suporte a aceitação é recusada
 * (EnforceSupportSessionAccountBoundaries): quem aceita é o titular.
 */
class LegalAcceptanceController extends Controller
{
    public function show(Request $request): Response|RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! TransversalAcceptance::required() || TransversalAcceptance::isCurrent($user)) {
            return redirect()->intended(route('dashboard'));
        }

        return Inertia::render('auth/ConditionsUpdate', [
            'acceptance' => TransversalAcceptance::form(),
            'supportSession' => $request->hasSession() && $request->session()->has('impersonator_id'),
            'closureRequested' => $user->isClosureRequested(),
        ]);
    }

    public function store(Request $request, RecordLegalAcceptance $record): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! TransversalAcceptance::required()) {
            return redirect()->route('dashboard');
        }

        Validator::make($request->all(), TransversalAcceptance::rules(), TransversalAcceptance::messages())->validate();

        // Um segundo clique (ou outro separador) não duplica: a versão em vigor já está aceite. A faixa da privacidade
        // não se toca: outras versões anunciadas continuam por ler.
        if (! TransversalAcceptance::isCurrent($user)) {
            try {
                $record->handle($user, LegalAcceptance::CONTEXT_RECONFIRMATION, RecordLegalAcceptance::contextFor($user), $request->string('conditions_text_hash')->value());
            } catch (UniqueConstraintViolationException) {
                // Outro pedido da mesma pessoa gravou-a entretanto: está aceite, uma vez.
            }
        }

        $request->session()->forget(RequireCurrentLegalAcceptance::DEFERRED_SESSION_KEY);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Condições aceites. Obrigado.')]);

        return redirect()->intended(route('dashboard'));
    }

    /** «Continuar só para consultar»: nesta sessão, navega-se sem voltar a este ecrã; criar e alterar continua suspenso. */
    public function defer(Request $request): RedirectResponse
    {
        if (TransversalAcceptance::required()) {
            $request->session()->put(RequireCurrentLegalAcceptance::DEFERRED_SESSION_KEY, LegalDocuments::declarationVersion());
        }

        // Um convite à espera só se aceita depois das condições: voltar a ele devolvia este mesmo ecrã.
        $intended = (string) $request->session()->get('url.intended', '');

        if (str_contains((string) parse_url($intended, PHP_URL_PATH), '/invitations/')) {
            $request->session()->forget('url.intended');
        }

        return redirect()->intended(route('dashboard'));
    }
}
