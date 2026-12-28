<?php

namespace App\Http\Controllers;

use App\Actions\HigherEducation\AcceptHigherEducationConditions;
use App\Models\User;
use App\Support\Entitlements\AccessState;
use App\Support\Entitlements\Entitlements;
use App\Support\HigherEducation\Conditions;
use App\Support\HigherEducation\ExperimentNotice;
use App\Support\Legal\PrivacyVersion;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * O ecrã de aceitação das condições para quem JÁ tem acesso ao Ensino Superior (concessão
 * administrativa, institucional ou autoativação anterior). Durante o acesso técnico ninguém
 * aceita em nome do professor.
 */
class HigherEducationConditionsController extends Controller
{
    public function __construct(private CurrentOrganization $currentOrganization) {}

    public function show(Request $request, Entitlements $entitlements): Response
    {
        $organization = $this->currentOrganization->get();
        $user = $this->actor($request);
        // Quem já aceitou volta aqui para reler o que aceitou, sem nada para assinalar.
        $acceptance = Conditions::currentAcceptance($organization, $user);

        return Inertia::render('auth/HigherEducationConditions', [
            'conditions' => Conditions::text(Conditions::mode($organization), ExperimentNotice::untilDate($organization)),
            // Autorizada para dados reais mas sem autenticação em dois passos: o ecrã só diz como a ativar.
            'twoFactorRequired' => Conditions::needsTwoFactor($organization, $user),
            // Uma conta só de consulta não pode aceitar: vê as condições, sem caixa.
            'readOnly' => $entitlements->accessStateFor($organization, 'higher_education') !== AccessState::Allowed,
            'acceptedOn' => $acceptance?->accepted_at->setTimezone($organization->timezone)->format('d/m/Y'),
            'specificConditionsPublished' => PrivacyVersion::higherEducationConditionsDate() !== null,
        ]);
    }

    public function store(Request $request, AcceptHigherEducationConditions $accept): RedirectResponse
    {
        abort_if($request->session()->has('impersonator_id'), 403);

        $organization = $this->currentOrganization->get();
        $user = $this->actor($request);
        $mode = Conditions::mode($organization);

        // Sem a autenticação em dois passos não há nada que aceitar: não se regista aceitação nenhuma.
        if (Conditions::needsTwoFactor($organization, $user)) {
            throw ValidationException::withMessages(['accept' => Conditions::refusal($organization, $user)]);
        }

        $request->validate([
            'version' => ['required', 'string'],
            'accept' => ['accepted'],
        ], [
            'accept.accepted' => __('Para continuar, é preciso aceitar as condições.'),
        ]);

        // Aceita-se o que se leu: se as condições mudaram entretanto, mostram-se as novas.
        if ($request->string('version')->value() !== Conditions::version($mode)) {
            throw ValidationException::withMessages(['accept' => __('As condições mudaram entretanto. Leia a versão atual.')]);
        }

        if (! Conditions::accepted($organization, $user)) {
            $accept->handle($organization, $user, $mode);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Condições aceites.')]);

        return to_route('higher-education.index');
    }

    private function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
