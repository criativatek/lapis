<?php

namespace App\Http\Middleware;

use App\Http\Middleware\Concerns\ChecksSafeHttpMethod;
use App\Models\User;
use App\Support\HigherEducation\Conditions;
use App\Support\Tenancy\CurrentOrganization;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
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

        $organization = $this->tenancy->get();

        if (Conditions::canWrite($organization, $user)) {
            return $next($request);
        }

        $message = Conditions::refusal($organization, $user);

        // Um pedido do Inertia não se redireciona: o Inertia toma o redirecionamento por êxito e o que
        // a pessoa escreveu perdia-se. Volta atrás com um erro, e a página fica como estava.
        if ($request->header('X-Inertia') !== null) {
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => $message,
                'persistent' => true,
                'action' => ['label' => __('Ver condições'), 'href' => route('higher-education.conditions')],
            ]);

            return back()->withErrors(['conditions' => $message]);
        }

        if ($request->expectsJson()) {
            // `reason` deixa o cliente distinguir este 403 de uma falta de permissão.
            return response()->json(['message' => $message, 'reason' => 'higher_education_conditions'], 403);
        }

        return redirect()->route('higher-education.conditions');
    }
}
