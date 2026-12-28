<?php

namespace Database\Factories;

use App\Models\AiPersonalConnection;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Chaves FALSAS, para testes: nunca uma chave real.
 *
 * @extends Factory<AiPersonalConnection>
 */
class AiPersonalConnectionFactory extends Factory
{
    protected $model = AiPersonalConnection::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $key = 'sk-or-v1-fake-'.bin2hex(random_bytes(12));

        return [
            'user_id' => User::factory(),
            'provider' => AiPersonalConnection::PROVIDER_OPENROUTER,
            'status' => AiPersonalConnection::ACTIVE,
            'credential' => $key,
            'credential_fingerprint' => hash('sha256', $key),
            'credential_hint' => substr($key, -4),
            'catalogue_version' => (string) config('lapis.ai.personal.catalogue.version'),
            'connected_at' => now(),
            'is_default_funding' => false,
        ];
    }

    public function asDefault(): static
    {
        return $this->state(['is_default_funding' => true]);
    }
}
