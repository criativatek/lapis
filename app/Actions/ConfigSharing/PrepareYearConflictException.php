<?php

declare(strict_types=1);

namespace App\Actions\ConfigSharing;

use RuntimeException;

/**
 * Uma escolha da página «Preparar o ano letivo» chocaria com algo que já existe
 * (ou com outra escolha do mesmo pedido) no ano de destino: o conjunto é
 * recusado, sem criar nada, e a mensagem diz qual. `field` é o bloco da página.
 */
final class PrepareYearConflictException extends RuntimeException
{
    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}
