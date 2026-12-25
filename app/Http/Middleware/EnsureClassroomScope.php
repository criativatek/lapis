<?php

namespace App\Http\Middleware;

use App\Http\Controllers\ClassroomController;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * As gravações da Sala de Aula trazem o âmbito da página que as fez (`X-Classroom-Scope`).
 * Se não for o da pessoa e organização com sessão agora — outra pessoa entrou no mesmo
 * navegador enquanto um separador antigo tinha uma alteração por gravar —, recusa-se com
 * 409 em vez de escrever o texto de uma pessoa na conta de outra.
 */
class EnsureClassroomScope
{
    public function __construct(protected CurrentOrganization $organization) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $sent = $request->header('X-Classroom-Scope');

        if ($user instanceof User && is_string($sent) && $sent !== ''
            && ! hash_equals(ClassroomController::storageScope($user, $this->organization), $sent)) {
            abort(409, __('A sessão mudou desde que a página foi aberta: a alteração não foi guardada.'));
        }

        return $next($request);
    }
}
