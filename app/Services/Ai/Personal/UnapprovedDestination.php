<?php

namespace App\Services\Ai\Personal;

use App\Services\Ai\AiRequestFailed;

/** A resposta veio de um destino fora da lista aprovada: incidente (ADR-0024). */
class UnapprovedDestination extends AiRequestFailed
{
    public static function answered(): self
    {
        return new self(
            'A personally funded request was answered by a destination that is not approved.',
            'A resposta veio de um destino não aprovado e foi rejeitada. A sua ligação pessoal foi suspensa.',
            'refused',
        );
    }
}
