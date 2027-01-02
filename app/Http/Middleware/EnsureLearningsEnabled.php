<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * As aprendizagens com identidade (biblioteca e associação às questões) só existem com a flag
 * `lapis.learnings.enabled` ligada: desligada, todas as suas rotas respondem 404 como se não
 * existissem. Corre ANTES da resolução dos parâmetros da rota (bootstrap/app.php), para nem uma
 * entrada existente nem um erro de validação deixarem perceber que há alguma coisa por trás.
 */
class EnsureLearningsEnabled
{
    public static function enabled(): bool
    {
        return (bool) config('lapis.learnings.enabled');
    }

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(self::enabled(), 404);

        return $next($request);
    }
}
