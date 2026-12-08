<?php

namespace App\Http\Controllers;

use App\Models\AcademicYear;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AcademicYearContextController extends Controller
{
    public function select(Request $request, AcademicYear $academic_year): RedirectResponse
    {
        $request->session()->put('academic_year_id', $academic_year->getKey());

        return redirect($this->returnPath($request) ?? route('dashboard'));
    }

    /**
     * Escolher o ano não expulsa o professor da página onde estava (E11) — mas
     * só volta quando isso é seguro: uma página do mesmo sítio, sem parâmetros
     * na rota. Uma rota com `{class}`, `{lesson}` ou outro recurso pertence a um
     * ano e pode não existir no ano escolhido; essas voltam ao Painel. A query
     * também fica de fora (pode trazer uma turma ou uma semana do outro ano).
     */
    private function returnPath(Request $request): ?string
    {
        $previous = $request->headers->get('referer');

        if (! is_string($previous) || $previous === '') {
            return null;
        }

        $parts = parse_url($previous);

        if ($parts === false || ($parts['host'] ?? null) !== $request->getHost()) {
            return null;
        }

        $path = $parts['path'] ?? '/';

        try {
            $route = app('router')->getRoutes()->match(Request::create($path, 'GET'));
        } catch (HttpException) {
            return null;
        }

        if ($route->parameterNames() !== [] || $route->getName() === null || $path === $request->getPathInfo()) {
            return null;
        }

        return $path;
    }
}
