<?php

namespace App\Http\Middleware;

use App\Models\TeachingLevels;
use App\Models\User;
use App\Support\HigherEducation\SelfService;
use App\Support\HigherEducation\TeachingEntry;
use App\Support\Navigation\HigherEducationContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * No Painel da escola: quem vem do superior (ou só leciona lá) é levado ao painel do superior, e
 * quem tem «ambos» pela primeira vez escolhe por onde começar. Uma sessão que já esteve na
 * escola fica na escola — a escola nunca fica inacessível. Sem a capacidade, ou sem a chave,
 * o pedido segue como sempre.
 */
class EnterTeachingContext
{
    public function __construct(private HigherEducationContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! SelfService::enabled() || ! $user instanceof User || ! $user->teaching_levels?->includesHigher() || ! $this->context->isAvailable()) {
            return $next($request);
        }

        $current = $request->session()->get(HigherEducationContext::LAST_CONTEXT_SESSION_KEY)
            ?? TeachingEntry::preferredContext($user);

        if ($current === HigherEducationContext::HIGHER) {
            return redirect()->route('higher-education.index');
        }

        if ($current === null && $user->teaching_levels === TeachingLevels::Both) {
            return redirect()->route('teaching-levels.start');
        }

        return $next($request);
    }
}
