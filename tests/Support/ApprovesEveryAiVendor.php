<?php

namespace Tests\Support;

/**
 * Para os testes do que os drivers não aprovados continuam a saber fazer (o
 * código fica; o uso não). A lista real — só a Anthropic — e a recusa dos
 * outros são testadas em `AiFeatureActivationTest`.
 */
trait ApprovesEveryAiVendor
{
    protected function approveEveryAiVendor(): void
    {
        config(['lapis.ai.approved_providers' => ['anthropic', 'gemini', 'chat-completions']]);
    }
}
