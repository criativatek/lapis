<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\TeachingLevels;
use App\Models\User;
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
    public function edit(): Response
    {
        return Inertia::render('settings/EducationLevels');
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'teaching_levels' => ['required', Rule::enum(TeachingLevels::class)],
        ], [
            'teaching_levels.required' => __('Escolha um dos níveis de ensino.'),
        ]);

        /** @var User $user */
        $user = $request->user();
        $user->forceFill(['teaching_levels' => $validated['teaching_levels']])->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Níveis de ensino guardados.')]);

        return to_route('settings.education-levels');
    }
}
