<?php

namespace App\Http\Middleware;

use App\Models\Organization;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A organização de ensaio não é uma conta do Backoffice (`PilotSandbox`): 404 em todas as rotas
 * que a nomeiem. As ações da ficha de uma conta mexem na PESSOA (palavra-passe, desativar,
 * apagar), e isso faz-se na sua organização real.
 */
class HidePilotSandboxFromBackoffice
{
    public function handle(Request $request, Closure $next): Response
    {
        $organization = $request->route('organization');

        if ($organization instanceof Organization) {
            abort_if($organization->isPilotSandbox(), 404);
        }

        return $next($request);
    }
}
