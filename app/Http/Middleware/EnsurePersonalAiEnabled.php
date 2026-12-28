<?php

namespace App\Http\Middleware;

use App\Services\Ai\Personal\PersonalAi;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Desligada (o estado de origem), a ligação pessoal de IA não existe: 404. */
class EnsurePersonalAiEnabled
{
    public function __construct(protected PersonalAi $personal) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->personal->providerEnabled('openrouter'), 404);

        return $next($request);
    }
}
