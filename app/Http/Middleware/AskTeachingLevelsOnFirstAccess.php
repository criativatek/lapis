<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\HigherEducation\FirstAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * No Painel, e só no Painel: uma conta nova ainda por perguntar vai primeiro à pergunta dos
 * níveis de ensino. Quem chega com outro destino (um convite, o plano) não é desviado. Durante o
 * acesso técnico não se pergunta: quem responde é o próprio professor.
 */
class AskTeachingLevelsOnFirstAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User
            && ! $request->session()->has('impersonator_id')
            && FirstAccess::isPending($user)) {
            return redirect()->route('first-access.teaching-levels');
        }

        return $next($request);
    }
}
