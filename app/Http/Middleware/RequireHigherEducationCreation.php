<?php

namespace App\Http\Middleware;

use App\Support\Entitlements\AccessState;
use App\Support\Entitlements\Entitlements;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * As rotas que CRIAM no Ensino Superior (ano letivo, unidade curricular, estudantes, grelha): fechadas
 * durante a conclusão restrita. Terminar o que já existe continua pelas outras rotas.
 */
class RequireHigherEducationCreation
{
    public function __construct(private Entitlements $entitlements) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->entitlements->accessState('higher_education') !== AccessState::Concluding) {
            return $next($request);
        }

        $message = __('O período de acesso ao ensino superior terminou e está em conclusão: pode consultar, terminar o trabalho em curso e exportar, mas não criar anos letivos, unidades curriculares, estudantes nem grelhas. Nada foi gravado.');

        // Como nas condições: um pedido do Inertia volta atrás com o erro, e o que a pessoa escreveu fica.
        if ($request->header('X-Inertia') !== null) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $message, 'persistent' => true]);

            return back()->withErrors(['conclusion' => $message]);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'reason' => 'higher_education_conclusion'], 403);
        }

        abort(403, $message);
    }
}
