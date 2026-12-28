<?php

namespace App\Services\Ai\Personal;

use App\Services\Ai\AiTextProvider;
use App\Services\Ai\AiUnavailable;

/** Um motor por pedido, com a credencial da ligação decidida — nunca a da plataforma. */
class PersonalProviderFactory
{
    public function make(AiFundingDecision $decision): AiTextProvider
    {
        $key = $decision->connection->credential;

        if ($key === null || $key === '') {
            throw AiUnavailable::personal('connection_invalid');
        }

        return new OpenRouterPersonalProvider(
            key: $key,
            model: $decision->model,
            timeout: (int) config('lapis.ai.timeout'),
            maxOutputTokens: (int) config('lapis.ai.max_output_tokens'),
        );
    }
}
