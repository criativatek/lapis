<?php

namespace App\Http\Middleware;

use App\Support\SupportSessions\ReservedAreas;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Numa sessão de suporte técnico, as áreas reservadas (`ReservedAreas`, hoje a Educação Especial e
 * Inclusão) respondem 403 a TUDO — também às leituras (GET), às exportações, às impressões e aos
 * descarregamentos —, com a mensagem «Área reservada: em acesso técnico, o conteúdo desta área não é
 * mostrado.». Sem dados na resposta.
 *
 * Fica antes da associação de modelos (bootstrap/app.php), como o irmão
 * `EnforceSupportSessionAccountBoundaries`: a recusa não depende de o registo existir, e um 404 de
 * associação não revela nada.
 */
class EnforceSupportSessionReservedAreas
{
    public function handle(Request $request, Closure $next): Response
    {
        if (ReservedAreas::inSupportSession($request) && ReservedAreas::of($request->route()) !== null) {
            abort(403, __(ReservedAreas::MESSAGE));
        }

        return $next($request);
    }
}
