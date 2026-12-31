<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Http\Controllers\Controller;
use App\Models\OrganizationType;
use App\Models\TrialReminderStage;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use App\Support\Trial\TrialNotices;
use App\Support\Trial\TrialReminderRecorder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * «Dispensar» o aviso de fim do período experimental Pro.
 *
 * Só a etapa EM VIGOR, e só pelo responsável da conta pessoal: dispensar uma
 * etapa que ainda não chegou esconderia um aviso que ninguém viu. Nunca numa
 * sessão de suporte técnico. A faixa e o cartão do Painel deixam de aparecer
 * para esta etapa; a informação continua em Configurações › Plano, e a etapa
 * seguinte aparece quando chegar.
 */
class TrialNoticeController extends Controller
{
    use RefusesDuringImpersonation;

    public function dismiss(Request $request, string $stage, CurrentOrganization $currentOrganization, TrialNotices $notices, TrialReminderRecorder $recorder): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);

        /** @var User $user */
        $user = $request->user();
        $organization = $currentOrganization->get();

        abort_unless(TrialNotices::enabled(), 404);
        abort_unless($organization->type === OrganizationType::Personal && $user->owns($organization), 403);

        $trial = $notices->trialOf($organization);
        $state = $trial === null ? null : $notices->assess($organization, $trial);

        // Já não está em vigor (aderiu, mudou o dia, …): não há nada a dispensar, e
        // voltar à página mostra o estado verdadeiro.
        if ($state === null || $state->stage !== TrialReminderStage::from($stage)) {
            return back();
        }

        // No Painel, o aviso inteiro; na faixa do topo, só a faixa.
        $recorder->dismiss($state, $request->input('channel') === 'strip' ? 'strip' : 'panel');

        return back();
    }
}
