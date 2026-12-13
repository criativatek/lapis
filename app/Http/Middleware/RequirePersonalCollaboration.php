<?php

namespace App\Http\Middleware;

use App\Http\Middleware\Concerns\ChecksSafeHttpMethod;
use App\Support\Collaboration\PersonalCollaboration;
use App\Support\Entitlements\AccessState;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A porta das rotas da colaboração direta entre contas pessoais
 * (docs/colaboracao-entre-contas-pessoais.md).
 *
 *  - CHAVE DESLIGADA (`lapis.personal_collaboration_enabled`): 404, como se as rotas não
 *    existissem.
 *  - SESSÃO DE SUPORTE (impersonação): 404 — o suporte da plataforma não lê estes pedidos.
 *  - SEM CONTA PESSOAL, ou sem `collaboration` na conta pessoal: 404 (nada a mostrar).
 *  - Conta pessoal só para consulta (assinatura suspensa): só leitura.
 *
 * As capacidades leem-se da CONTA PESSOAL, seja qual for a organização em que a pessoa está a
 * trabalhar: a relação é entre pessoas.
 */
class RequirePersonalCollaboration
{
    use ChecksSafeHttpMethod;

    public function __construct(private readonly PersonalCollaboration $collaboration) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! PersonalCollaboration::enabled()
            || $user === null
            || $request->session()->has('impersonator_id')
            || ! $this->collaboration->participates($user)
        ) {
            abort(404);
        }

        if ($this->collaboration->state($user) === AccessState::ReadOnly && ! $this->requestIsSafe($request)) {
            abort(403, __('A sua conta pessoal está temporariamente só para consulta — a assinatura está suspensa.'));
        }

        return $next($request);
    }
}
