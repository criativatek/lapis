<?php

namespace App\Http\Middleware;

use App\Support\HigherEducation\SelfService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Quem abre «Configurações › Níveis de ensino»: com a disponibilização ligada, qualquer conta;
 * sem ela, o mesmo portão de sempre (`module:higher_education`) e nada se grava.
 */
class EnsureEducationLevelsPage
{
    public function __construct(private RequireModule $requireModule) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (SelfService::enabled()) {
            return $next($request);
        }

        abort_unless($request->isMethodSafe(), 404);

        return $this->requireModule->handle($request, $next, 'higher_education');
    }
}
