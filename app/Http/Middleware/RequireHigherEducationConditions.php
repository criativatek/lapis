<?php

namespace App\Http\Middleware;

use App\Http\Middleware\Concerns\ChecksSafeHttpMethod;
use App\Models\EducationLevel;
use App\Models\Enrollment;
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

    /**
     * @param  string|null  $scope  `students`: a rota serve também a escola, e o portão só se aplica
     *                              quando os alunos do pedido têm inscrições no ensino superior.
     */
    public function handle(Request $request, Closure $next, ?string $scope = null): Response
    {
        if ($this->requestIsSafe($request) || ($scope === 'students' && ! $this->touchesHigherEducation($request))) {
            return $next($request);
        }

        /** @var User $user */
        $user = $request->user();

        $organization = $this->tenancy->get();

        if (Conditions::canWrite($organization, $user)) {
            return $next($request);
        }

        $message = Conditions::refusal($organization, $user);
        // Sem 2FA, o aviso leva a Configurações › Segurança; sem a aceitação, às condições.
        $action = Conditions::refusalAction($organization, $user, $request->hasSession() && $request->session()->has('impersonator_id'));

        // Um pedido do Inertia não se redireciona: o Inertia toma o redirecionamento por êxito e o que
        // a pessoa escreveu perdia-se. Volta atrás com um erro, e a página fica como estava.
        if ($request->header('X-Inertia') !== null) {
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => $message,
                'persistent' => true,
                ...($action === null ? [] : ['action' => [...$action, 'newTab' => true]]),
            ]);

            return back()->withErrors(['conditions' => $message]);
        }

        if ($request->expectsJson()) {
            // `reason` deixa o cliente distinguir este 403 de uma falta de permissão.
            return response()->json(['message' => $message, 'reason' => 'higher_education_conditions', 'action' => $action], 403);
        }

        return redirect()->route('higher-education.conditions');
    }

    /** Os alunos nomeados pelo pedido de união (`keep`/`absorb` ou `students`), na organização em vista. */
    private function touchesHigherEducation(Request $request): bool
    {
        $ulids = array_filter(
            [$request->input('keep'), $request->input('absorb'), ...array_values((array) $request->input('students'))],
            'is_string',
        );

        return $ulids !== [] && Enrollment::query()
            ->whereHas('student', fn ($query) => $query->whereIn('ulid', $ulids))
            ->whereHas('schoolClass.academicYear', fn ($query) => $query->where('education_level', EducationLevel::Higher))
            ->exists();
    }
}
