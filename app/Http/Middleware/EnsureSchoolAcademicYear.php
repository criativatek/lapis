<?php

namespace App\Http\Middleware;

use App\Models\AcademicYear;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Análoga a EnsureSchoolClass, para `{academic_year}`: um ano letivo do ensino superior não existe
 * para as rotas do básico/secundário (editar, eliminar, exceções do calendário, sugestões de
 * feriados, «Preparar o ano letivo»): 404. O superior tem as suas próprias rotas (`/superior`).
 *
 * Lê o ano já resolvido pelo `SubstituteBindings`, por isso corre depois dele.
 */
class EnsureSchoolAcademicYear
{
    public function handle(Request $request, Closure $next): Response
    {
        $year = $request->route('academic_year');

        abort_if($year instanceof AcademicYear && $year->isHigherEducation(), 404);

        return $next($request);
    }
}
