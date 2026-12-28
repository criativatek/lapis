<?php

namespace App\Services\Ai\Personal;

use RuntimeException;

/** A associação ou a verificação falhou. A mensagem é para o professor e não leva segredos. */
class PersonalConnectionFailed extends RuntimeException
{
    protected function __construct(string $message, public readonly string $reason, public readonly ?string $keyPageUrl = null)
    {
        parent::__construct($message);
    }

    public static function state(): self
    {
        return new self('O pedido de ligação expirou ou não é válido. Comece de novo.', 'state');
    }

    public static function cancelled(): self
    {
        return new self('A ligação foi cancelada. Nada foi guardado.', 'cancelled');
    }

    public static function exchange(): self
    {
        return new self('Não foi possível concluir a ligação com o OpenRouter. Nada foi guardado.', 'exchange');
    }

    public static function orphanKey(string $keyPageUrl): self
    {
        return new self(
            'A ligação não foi guardada, mas pode ter ficado uma chave criada na sua conta OpenRouter. Use a ligação nesta página para a gerir ou apagar.',
            'orphan_key',
            $keyPageUrl,
        );
    }

    public static function rejected(): self
    {
        return new self('O OpenRouter recusou a chave. Volte a ligar a sua conta.', 'rejected');
    }

    public static function unreachable(): self
    {
        return new self('Não foi possível contactar o OpenRouter. Tente novamente dentro de instantes.', 'unreachable');
    }
}
