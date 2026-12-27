<?php

namespace App\Http\Middleware;

use App\Http\Middleware\Concerns\ChecksSafeHttpMethod;
use App\Models\User;
use App\Support\HigherEducation\Conditions;
use App\Support\Tenancy\CurrentOrganization;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sem a aceitação da versão em vigor das condições, o Ensino Superior fica para consulta e
 * exportação: nenhum pedido de escrita chega ao controlador.
 */
class RequireHigherEducationConditions
{
    use ChecksSafeHttpMethod;

    public function __construct(private CurrentOrganization $tenancy) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->requestIsSafe($request)) {
            return $next($request);
        }

        /** @var User $user */
        $user = $request->user();

        if (Conditions::accepted($this->tenancy->get(), $user)) {
            return $next($request);
        }

        $message = __('Antes de alterar dados do ensino superior, é preciso aceitar as condições em vigor. Nada foi gravado.');
        abort_if($request->expectsJson(), 403, $message);

        return redirect()->route('higher-education.conditions');
    }
}
