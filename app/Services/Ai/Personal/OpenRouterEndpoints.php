<?php

namespace App\Services\Ai\Personal;

/** Os endereços oficiais. Constantes, e não configuração: o ambiente não os desvia. */
final class OpenRouterEndpoints
{
    public const AUTHORIZE = 'https://openrouter.ai/auth';

    public const EXCHANGE = 'https://openrouter.ai/api/v1/auth/keys';

    public const KEY = 'https://openrouter.ai/api/v1/key';

    public const MODELS = 'https://openrouter.ai/api/v1/models';

    public const CHAT_COMPLETIONS = 'https://openrouter.ai/api/v1/chat/completions';

    /** A página onde o professor apaga a chave, identificada pelo SHA-256 dela. */
    public const KEY_PAGE = 'https://openrouter.ai/keys/';
}
