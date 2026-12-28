<?php

namespace App\Services\Ai\Personal;

use App\Models\AiPersonalConnection;

/**
 * Os interruptores e o catálogo aprovado das ligações pessoais (ADR-0024), lidos
 * num só sítio. Falha fechada: sem configuração não há nada.
 */
class PersonalAi
{
    public const MODULE = 'ai_personal_connection';

    public function enabled(): bool
    {
        return (bool) config('lapis.ai.personal.enabled');
    }

    public function providerEnabled(string $provider): bool
    {
        return $this->enabled()
            && $provider === AiPersonalConnection::PROVIDER_OPENROUTER
            && (bool) config("lapis.ai.personal.providers.{$provider}.enabled");
    }

    public function catalogueVersion(): string
    {
        return (string) config('lapis.ai.personal.catalogue.version');
    }

    /**
     * @return array<string, array{label: string, providers: list<string>, max_price: array{prompt: int|float, completion: int|float}}>
     */
    public function models(): array
    {
        return (array) config('lapis.ai.personal.catalogue.models', []);
    }

    /**
     * O modelo aprovado pedido, ou a predefinição quando nenhum foi escolhido.
     * Um modelo escolhido que já saiu do catálogo NÃO é substituído: null.
     *
     * @return array{id: string, label: string, providers: list<string>, max_price: array{prompt: int|float, completion: int|float}}|null
     */
    public function model(?string $chosen): ?array
    {
        $id = $chosen ?? (string) config('lapis.ai.personal.catalogue.default');
        $entry = $this->models()[$id] ?? null;

        if ($entry === null || $entry['providers'] === []) {
            return null;
        }

        return ['id' => $id, ...$entry];
    }
}
