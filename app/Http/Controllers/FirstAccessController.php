<?php

namespace App\Http\Controllers;

use App\Models\TeachingLevels;
use App\Models\User;
use App\Support\HigherEducation\Activation;
use App\Support\HigherEducation\FirstAccess;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * O ecrã do primeiro acesso. Nada vem pré-selecionado; «Decidir depois» segue para a escola com a
 * preferência por definir. A pergunta faz-se uma vez.
 */
class FirstAccessController extends Controller
{
    public function show(Request $request): Response|RedirectResponse
    {
        return FirstAccess::isPending($this->actor($request))
            ? Inertia::render('auth/TeachingLevels')
            : redirect()->route('dashboard');
    }

    public function store(Request $request, Activation $activation, CurrentOrganization $organization): RedirectResponse
    {
        abort_unless(FirstAccess::isPending($this->actor($request)) && ! $request->session()->has('impersonator_id'), 403);

        $validated = $request->validate([
            'teaching_levels' => ['required', Rule::enum(TeachingLevels::class)],
        ], [
            'teaching_levels.required' => __('Escolha um dos níveis de ensino, ou use «Decidir depois».'),
        ]);

        $user = $this->actor($request);
        $user->forceFill(['teaching_levels' => $validated['teaching_levels']])->save();
        FirstAccess::answered($user);

        // Quem leciona no superior e pode ativá-lo vai às condições; o resto segue para o Painel.
        if ($user->teaching_levels?->includesHigher()
            && $activation->status($organization->get(), $user) === Activation::AVAILABLE) {
            return redirect()->route('higher-education.activation');
        }

        return redirect()->route('dashboard');
    }

    public function skip(Request $request): RedirectResponse
    {
        abort_unless(FirstAccess::isPending($this->actor($request)) && ! $request->session()->has('impersonator_id'), 403);

        FirstAccess::answered($this->actor($request));

        return redirect()->route('dashboard');
    }

    private function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
