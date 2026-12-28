<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Ai\Gateway\AiFeatureSwitches;
use App\Services\Ai\Gateway\AiUseCase;
use App\Services\Audit\AuditLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Admin → Inteligência Artificial: o interruptor de cada funcionalidade.
 *
 * Só `platform-admin` (middleware do grupo de rotas). Uma alteração, um registo
 * de auditoria de plataforma. Ligar uma funcionalidade não liga o motor: o
 * interruptor global continua a mandar.
 */
class AdminAiFeatureController extends Controller
{
    public function __construct(protected AiFeatureSwitches $switches, protected AuditLog $audit) {}

    public function update(Request $request, AiUseCase $useCase): RedirectResponse
    {
        abort_if($useCase->capability() === null, 404);

        $on = (bool) $request->validate(['enabled' => ['required', 'boolean']])['enabled'];

        if ($on && ! $useCase->isSwitchable()) {
            throw ValidationException::withMessages(['enabled' => (string) $useCase->exclusionSentence()]);
        }

        if ($this->switches->set($useCase, $on)) {
            $this->audit->recordPlatform(
                $on ? 'ai.feature_enabled' : 'ai.feature_disabled',
                $request->user(),
                summary: 'Funcionalidade de IA '.($on ? 'ligada' : 'desligada').': '.$useCase->label().'.',
                properties: ['use_case' => $useCase->value],
            );
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $on
            ? __('Funcionalidade ligada.')
            : __('Funcionalidade desligada.')]);

        return back();
    }
}
