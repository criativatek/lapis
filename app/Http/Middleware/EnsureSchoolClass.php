<?php

namespace App\Http\Middleware;

use App\Models\SchoolClass;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A guarda única das rotas por turma da ESCOLA: uma turma cujo ano letivo é do ensino
 * superior (uma unidade curricular) não existe para o básico/secundário — a rota responde
 * 404, como se a turma não existisse, em vez de abrir a Pauta, o Quadro Síntese, o Inovar
 * ou qualquer outro ecrã da escola sobre dados do superior (que têm a sua área, `/superior`).
 *
 * Lê a turma já resolvida pelo `SubstituteBindings` (`$request->route('class')`), por isso
 * corre depois dele (ver `bootstrap/app.php`); numa rota sem `{class}` não faz nada. Aplica-se
 * a GRUPOS de rotas (`->middleware('school-class')`), para que uma rota nova dentro do grupo
 * fique protegida sem ninguém se lembrar.
 */
class EnsureSchoolClass
{
    public function handle(Request $request, Closure $next): Response
    {
        $class = $request->route('class');

        if ($class instanceof SchoolClass && $class->academicYear?->isHigherEducation()) {
            abort(404);
        }

        return $next($request);
    }
}
