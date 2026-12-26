<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\TeachingLevels;
use App\Models\User;
use App\Support\HigherEducation\SelfService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «Configurações › Níveis de ensino»: a preferência «Níveis em que leciono». Guardá-la não
 * transforma, elimina nem esconde dado nenhum, e pode mudar-se sempre.
 */
class EducationLevelsController extends Controller
{
    public function edit(Request $request): Response
    {
        // No acesso técnico a preferência é do próprio: a página é só de consulta. Sem a chave,
        // a página é a de sempre, sem props novas.
        return Inertia::render('settings/EducationLevels', SelfService::enabled() && $request->session()->has('impersonator_id')
            ? ['readOnly' => true]
            : []);
    }

    public function update(Request $request): RedirectResponse
    {
        abort_if($request->session()->has('impersonator_id'), 403, __('No acesso técnico, os níveis de ensino são só de consulta.'));

        $validated = $request->validate([
            'teaching_levels' => ['required', Rule::enum(TeachingLevels::class)],
        ], [
            'teaching_levels.required' => __('Escolha um dos níveis de ensino.'),
        ]);

        /** @var User $user */
        $user = $request->user();
        $user->forceFill(['teaching_levels' => $validated['teaching_levels']]);

        // Passar a «ambos» volta a perguntar por onde começar.
        if ($user->isDirty('teaching_levels')) {
            $user->forceFill(['last_teaching_context' => null]);
        }

        $user->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Níveis de ensino guardados.')]);

        return to_route('settings.education-levels');
    }
}
