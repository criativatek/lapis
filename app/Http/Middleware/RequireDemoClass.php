<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A porta das rotas da turma de demonstração (`/demonstracao/*`).
 *
 * CHAVE DESLIGADA (`lapis.demo_class_enabled`, desligada por defeito): 404, como
 * se as rotas não existissem. Vem antes do resto do grupo, para que nem a
 * leitura do snapshot nem a oferta do perfil cheguem a correr.
 */
class RequireDemoClass
{
    public static function enabled(): bool
    {
        return (bool) config('lapis.demo_class_enabled', false);
    }

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(self::enabled(), 404);

        return $next($request);
    }
}
