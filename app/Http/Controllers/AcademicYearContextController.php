<?php

namespace App\Http\Controllers;

use App\Models\AcademicYear;
use App\Support\Navigation\HigherEducationContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AcademicYearContextController extends Controller
{
    public function select(Request $request, AcademicYear $academic_year): RedirectResponse
    {
        // Um ano do ensino superior põe a interface no contexto do superior; um da escola
        // (re)põe-na na escola. Cada nível guarda o seu ano (a seleção da escola não se perde).
        if ($academic_year->isHigherEducation()) {
            // Sem a capacidade, um ano do superior não é selecionável: nada se grava, nem em
            // `academic_year_id` (o da escola), e quem pede volta ao Painel.
            if (! app(HigherEducationContext::class)->isAvailable()) {
                return to_route('dashboard');
            }

            $request->session()->put(HigherEducationContext::SESSION_KEY, $academic_year->getKey());
            $request->session()->put(HigherEducationContext::LAST_CONTEXT_SESSION_KEY, HigherEducationContext::HIGHER);

            return to_route('higher-education.index');
        }

        // Decisão de 23/12: escolher o ano da escola NÃO esquece o do superior — cada nível
        // preserva o seu ano. O contexto mostrado passa a ser o da escola.
        $request->session()->put('academic_year_id', $academic_year->getKey());
        $request->session()->put(HigherEducationContext::LAST_CONTEXT_SESSION_KEY, HigherEducationContext::SCHOOL);

        $routeName = $this->returnRouteName($request);

        return to_route($routeName ?? 'dashboard');
    }

    /**
     * Sair do contexto do ensino superior: volta à escola, com o ano da escola que já estava
     * selecionado. Não apaga nada — e, desde a decisão de 23/12, também não esquece o ano do
     * superior: só regista que o último contexto mostrado é o da escola.
     */
    public function leaveHigherEducation(Request $request): RedirectResponse
    {
        $request->session()->put(HigherEducationContext::LAST_CONTEXT_SESSION_KEY, HigherEducationContext::SCHOOL);

        return to_route('dashboard');
    }

    /**
     * Escolher o ano não expulsa o professor da página onde estava (E11) — mas
     * só volta quando isso é seguro: uma página do mesmo sítio, sem parâmetros
     * na rota. Uma rota com `{class}`, `{lesson}` ou outro recurso pertence a um
     * ano e pode não existir no ano escolhido; essas voltam ao Painel. A query
     * também fica de fora (pode trazer uma turma ou uma semana do outro ano).
     */
    private function returnRouteName(Request $request): ?string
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

        // Nunca se reutiliza o texto do Referer: só o NOME de uma rota resolvida
        // aqui, e a URL é gerada pelo servidor. Um caminho que começa por `//`
        // ou traz `\` seria lido pelo browser como outro sítio.
        if (str_contains($path, '\\') || str_contains(rawurldecode($path), '\\') || str_starts_with($path, '//') || str_contains(rawurldecode($path), '//')) {
            return null;
        }

        try {
            $route = app('router')->getRoutes()->match(Request::create($path, 'GET'));
        } catch (HttpException) {
            return null;
        }

        if ($route->parameterNames() !== [] || $route->getName() === null || $path === $request->getPathInfo() || ! in_array('GET', $route->methods(), true)) {
            return null;
        }

        return $route->getName();
    }
}
