<?php

namespace App\Http\Controllers;

use App\Actions\HigherEducation\ActivateExperimentalAccess;
use App\Models\TeachingLevels;
use App\Models\User;
use App\Support\HigherEducation\Activation;
use App\Support\HigherEducation\Conditions;
use App\Support\HigherEducation\ExperimentalPeriod;
use App\Support\HigherEducation\SelfService;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * O ecrã das condições da fase experimental e a ativação. Sem a chave não existe; durante o
 * acesso técnico ninguém aceita condições em nome do professor.
 */
class HigherEducationActivationController extends Controller
{
    public function __construct(private CurrentOrganization $currentOrganization) {}

    public function show(Request $request, Activation $activation): Response|RedirectResponse
    {
        abort_unless(SelfService::enabled(), 404);
        $organization = $this->currentOrganization->get();

        if ($activation->status($organization, $this->actor($request)) !== Activation::AVAILABLE) {
            return redirect()->route('settings.education-levels');
        }

        return Inertia::render('auth/ActivateHigherEducation', [
            'conditions' => Conditions::text(Conditions::SYNTHETIC, ExperimentalPeriod::endsAt($organization->timezone)?->setTimezone($organization->timezone)->format('d/m/Y')),
        ]);
    }

    public function store(Request $request, ActivateExperimentalAccess $activate): RedirectResponse
    {
        abort_unless(SelfService::enabled(), 404);
        abort_if($request->session()->has('impersonator_id'), 403);

        $request->validate(['accept' => ['accepted'], 'version' => ['nullable', 'string']], [
            'accept.accepted' => __('Para ativar, é preciso aceitar as condições da fase experimental.'),
        ]);

        // Regista-se a versão que a pessoa teve à vista: se entretanto mudou, mostra-se a nova.
        if ($request->string('version')->value() !== Conditions::version(Conditions::SYNTHETIC)) {
            throw ValidationException::withMessages(['accept' => __('As condições mudaram entretanto. Leia a versão atual.')]);
        }

        $user = $this->actor($request);
        $activate->handle($this->currentOrganization->get(), $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Ensino superior ativado.')]);

        // Quem leciona nos dois níveis e ainda não esteve em nenhum escolhe por onde começar.
        return redirect()->route($user->teaching_levels === TeachingLevels::Both && $user->last_teaching_context === null
            ? 'teaching-levels.start'
            : 'higher-education.index');
    }

    private function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
