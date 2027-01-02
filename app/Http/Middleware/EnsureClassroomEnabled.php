<?php

namespace App\Http\Middleware;

use App\Support\Classroom\ClassroomAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A Sala de Aula só existe para quem a tem (ClassroomAccess): para os outros, todas as suas
 * rotas respondem 404 como se não existissem. Corre ANTES da resolução dos parâmetros da rota
 * (bootstrap/app.php) e da validação, para nem um item existente nem um erro de validação
 * deixarem perceber que há alguma coisa por trás.
 */
class EnsureClassroomEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(ClassroomAccess::allows($request->user()), 404);

        return $next($request);
    }
}
