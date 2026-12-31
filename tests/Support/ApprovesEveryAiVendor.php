<?php

namespace Tests\Support;

use App\Services\Ai\AiTextProviders;

/**
 * Para os testes do que os drivers não aprovados continuam a saber fazer (o
 * código fica; o uso não). A lista real — só a Anthropic — e a recusa dos
 * outros são testadas em `AiFeatureActivationTest`.
 *
 * Põe também em vigor a lista de subcontratantes que identifica a Google e a
 * Anthropic (`ListsAiVendorsInForce`) e, só aqui, trata como listado o driver
 * genérico `chat-completions`, que nenhuma versão da lista identifica. A regra
 * verdadeira é testada em `AiProviderListingTest`, sem este atalho.
 */
trait ApprovesEveryAiVendor
{
    use ListsAiVendorsInForce;

    protected function approveEveryAiVendor(): void
    {
        config(['lapis.ai.approved_providers' => ['anthropic', 'gemini', 'chat-completions']]);
        $this->listAiVendorsInForce();

        $this->app->forgetInstance(AiTextProviders::class);
        $this->app->singleton(AiTextProviders::class, fn ($app): AiTextProviders => new class($app) extends AiTextProviders
        {
            public function isListed(?string $provider): bool
            {
                return $provider === 'chat-completions' || parent::isListed($provider);
            }
        });
    }
}
