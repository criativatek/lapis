<?php

namespace Tests\Concerns;

use App\Models\AiPersonalConnection;
use App\Models\Module;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\User;
use App\Services\Ai\Personal\PersonalAi;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Support\Facades\Http;

/** Ligações pessoais de IA com fornecedor SIMULADO: nenhuma chamada sai dos testes. */
trait UsesPersonalAi
{
    private const FAKE_KEY = 'sk-or-v1-SENTINELA-nunca-real-9f3a';

    private function enablePersonalAi(bool $on = true): void
    {
        Http::preventStrayRequests();

        config([
            'lapis.ai.personal.enabled' => $on,
            'lapis.ai.personal.providers.openrouter.enabled' => $on,
        ]);
    }

    private function override(Organization $organization, string $moduleKey, bool $enabled = true): void
    {
        OrganizationModuleOverride::withoutGlobalScope('organization')->updateOrCreate(
            // O direito ainda não está no catálogo publicado: os testes criam-no.
            ['organization_id' => $organization->getKey(), 'module_id' => Module::firstOrCreate(['key' => $moduleKey], ['name' => $moduleKey])->getKey()],
            ['enabled' => $enabled],
        );

        app(Entitlements::class)->flush();
    }

    /** Um professor com o direito à ligação pessoal (e a organização resolvida). */
    private function entitledTeacher(): User
    {
        $user = User::factory()->create();
        app(CurrentOrganization::class)->set($user->personalOrganization());
        $this->override($user->personalOrganization(), PersonalAi::MODULE);

        return $user;
    }

    /** @param array<string, mixed> $attributes */
    private function connectionFor(User $user, array $attributes = []): AiPersonalConnection
    {
        return AiPersonalConnection::factory()->asDefault()->create([
            'user_id' => $user->getKey(),
            'credential' => self::FAKE_KEY,
            'credential_fingerprint' => hash('sha256', self::FAKE_KEY),
            ...$attributes,
        ]);
    }

    /** @return array<string, mixed> */
    private function completion(string $destination = 'Anthropic', float $cost = 0.000123): array
    {
        return [
            'provider' => $destination,
            'model' => 'anthropic/claude-haiku-5.5',
            'choices' => [['message' => ['content' => 'Resposta simulada.']]],
            'usage' => ['prompt_tokens' => 11, 'completion_tokens' => 5, 'cost' => $cost],
        ];
    }
}
