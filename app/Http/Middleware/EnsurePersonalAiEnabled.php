<?php

namespace App\Http\Middleware;

use App\Models\AiPersonalConnection;
use App\Models\User;
use App\Services\Ai\Personal\PersonalAi;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Desligada (o estado de origem), a ligação pessoal de IA não existe: 404.
 *
 * `keep`: ver, mudar a predefinição e apagar a chave continuam abertos a quem já
 * tem uma ligação (ou a desligou há pouco). Desligar o interruptor não pode
 * prender ninguém a uma escolha nem a uma chave guardada.
 */
class EnsurePersonalAiEnabled
{
    public function __construct(protected PersonalAi $personal) {}

    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        abort_unless(
            $this->personal->providerEnabled('openrouter') || ($mode === 'keep' && $this->hasSomethingToManage($request->user())),
            404,
        );

        return $next($request);
    }

    private function hasSomethingToManage(mixed $user): bool
    {
        return $user instanceof User && AiPersonalConnection::query()
            ->ownedBy($user)
            ->where(fn ($query) => $query
                ->where('status', '!=', AiPersonalConnection::REVOKED)
                ->orWhere('revoked_at', '>=', now()->subDays(AiPersonalConnection::OLD_KEY_DAYS)))
            ->exists();
    }
}
