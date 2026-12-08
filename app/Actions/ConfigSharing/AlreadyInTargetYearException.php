<?php

declare(strict_types=1);

namespace App\Actions\ConfigSharing;

use RuntimeException;

/** Um perfil escolhido para reutilizar já tem um equivalente no ano de destino. */
final class AlreadyInTargetYearException extends RuntimeException
{
    public function __construct(string $profileName)
    {
        parent::__construct(__('Já existe um perfil equivalente a «:name» neste ano letivo.', ['name' => $profileName]));
    }
}
