<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shuts a deactivated account out, whichever door it came through.
 *
 * Deliberately a middleware on the whole `web` group rather than a
 * `Fortify::authenticateUsing` callback. The login form is only one way into
 * this application: there are also passkeys, the "remember me" cookie, and —
 * the case that matters most — the session of somebody who was already inside
 * when the operator deactivated them. A check at the login form would let all
 * three straight past. Here, the very next request logs them out.
 *
 * Runs BEFORE ResolveOrganization, so a deactivated user never resolves a
 * tenant and never reaches a query that would need one.
 *
 * The same door closes on an account whose definitive closure is PENDING
 * (`User::isClosurePending()`): the window ended, a file could not be removed,
 * and until that is resolved the account must stay shut — never half-closed.
 */
class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            return $next($request);
        }

        if (! $user->isActive()) {
            // On the login form's own field, so the message lands where the person
            // is looking rather than in a flash they have to go find.
            return $this->shutOut($request, __('A sua conta foi desativada. Contacte o suporte do Lapispro.'));
        }

        // Um encerramento definitivo PENDENTE (a janela terminou e um ficheiro ficou por
        // eliminar) mantém a conta fechada até a falha se resolver: a pessoa pediu o
        // encerramento e já não o pode cancelar; o que falta é trabalho da plataforma.
        if ($user->isClosurePending()) {
            return $this->shutOut($request, __('O encerramento desta conta, que pediu, está a ser concluído e já não é possível iniciar sessão. Se tiver alguma dúvida, contacte o suporte do Lapispro.'));
        }

        return $next($request);
    }

    protected function shutOut(Request $request, string $message): Response
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Inertia::clearHistory();

        return redirect()->route('login')->withErrors(['email' => $message]);
    }
}
