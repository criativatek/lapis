<?php

namespace App\Services\Ai\Personal;

use App\Models\User;
use Illuminate\Contracts\Session\Session;

/**
 * O fluxo OAuth PKCE S256. O `state` e o `code_verifier` ficam na sessão do
 * servidor, são de uso único, expiram e pertencem a quem começou; o verifier
 * nunca vai num endereço.
 */
class OpenRouterAuthorization
{
    private const SESSION_KEY = 'ai.personal.openrouter.pkce';

    private const LIFETIME_MINUTES = 10;

    /** O endereço de autorização oficial, com um novo par gerado. */
    public function start(Session $session, User $user, string $callbackUrl): string
    {
        $state = $this->random();
        $verifier = $this->random();

        $session->put(self::SESSION_KEY, [
            'state' => $state,
            'verifier' => $verifier,
            'user_id' => $user->getKey(),
            'expires_at' => now()->addMinutes(self::LIFETIME_MINUTES)->getTimestamp(),
        ]);

        return OpenRouterEndpoints::AUTHORIZE.'?'.http_build_query([
            'callback_url' => $callbackUrl,
            'code_challenge' => $this->base64Url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
            'state' => $state,
            'key_label' => 'Lapispro',
            'limit' => (int) config('lapis.ai.personal.providers.openrouter.suggested_key_limit_usd'),
            'expiration' => (string) config('lapis.ai.personal.providers.openrouter.suggested_key_expiration'),
        ]);
    }

    /**
     * O `code_verifier` do pedido que este regresso conclui. O pedido pendente é
     * consumido sempre, válido ou não.
     *
     * @throws PersonalConnectionFailed
     */
    public function consume(Session $session, User $user, mixed $state): string
    {
        $pending = $session->pull(self::SESSION_KEY);

        if (! is_array($pending)
            || ! is_string($state)
            || ! hash_equals((string) ($pending['state'] ?? ''), $state)
            || ($pending['user_id'] ?? null) !== $user->getKey()
            || (int) ($pending['expires_at'] ?? 0) < now()->getTimestamp()) {
            throw PersonalConnectionFailed::state();
        }

        return (string) $pending['verifier'];
    }

    private function random(): string
    {
        return $this->base64Url(random_bytes(32));
    }

    private function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
