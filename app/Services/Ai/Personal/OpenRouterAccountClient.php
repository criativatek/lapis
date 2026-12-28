<?php

namespace App\Services\Ai\Personal;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;

/**
 * As chamadas à conta do professor que NÃO consomem inferência: trocar o código
 * pela chave, ler a chave e listar modelos. Nenhuma exceção HTTP sai daqui.
 */
class OpenRouterAccountClient
{
    /**
     * @return array{key: string, userId: string|null}
     *
     * @throws PersonalConnectionFailed
     */
    public function exchange(#[SensitiveParameter] string $code, #[SensitiveParameter] string $verifier): array
    {
        $response = $this->send(fn () => $this->request()->asJson()->post(OpenRouterEndpoints::EXCHANGE, [
            'code' => $code,
            'code_verifier' => $verifier,
            'code_challenge_method' => 'S256',
        ]));

        $key = $response->json('key');
        $userId = $response->json('user_id');

        if (! $response->successful() || ! is_string($key) || $key === '') {
            throw PersonalConnectionFailed::exchange();
        }

        return ['key' => $key, 'userId' => is_scalar($userId) ? mb_substr((string) $userId, 0, 191) : null];
    }

    /**
     * O estado da chave (limite e consumo, em USD), sem custo.
     *
     * @return array{limit: float|null, limitRemaining: float|null, usage: float|null}
     *
     * @throws PersonalConnectionFailed
     */
    public function keyStatus(#[SensitiveParameter] string $key): array
    {
        $response = $this->send(fn () => $this->request()->withToken($key)->get(OpenRouterEndpoints::KEY));

        if ($response->status() === 401) {
            throw PersonalConnectionFailed::rejected();
        }

        if (! $response->successful() || ! is_array($response->json('data'))) {
            throw PersonalConnectionFailed::unreachable();
        }

        $number = fn (mixed $value): ?float => is_int($value) || is_float($value) ? (float) $value : null;

        return [
            'limit' => $number($response->json('data.limit')),
            'limitRemaining' => $number($response->json('data.limit_remaining')),
            'usage' => $number($response->json('data.usage')),
        ];
    }

    /**
     * Os identificadores dos modelos que a conta vê.
     *
     * @return list<string>
     *
     * @throws PersonalConnectionFailed
     */
    public function models(#[SensitiveParameter] string $key): array
    {
        $response = $this->send(fn () => $this->request()->withToken($key)->get(OpenRouterEndpoints::MODELS));

        if (! $response->successful() || ! is_array($response->json('data'))) {
            throw PersonalConnectionFailed::unreachable();
        }

        return array_values(array_filter(array_column($response->json('data'), 'id'), 'is_string'));
    }

    private function request(): PendingRequest
    {
        return Http::timeout(15)->connectTimeout(5)->acceptJson()->withOptions(['allow_redirects' => false]);
    }

    /**
     * @param  \Closure(): Response  $call
     */
    private function send(\Closure $call): Response
    {
        try {
            return $call();
        } catch (ConnectionException) {
            throw PersonalConnectionFailed::unreachable();
        }
    }
}
