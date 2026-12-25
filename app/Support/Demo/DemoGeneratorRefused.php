<?php

namespace App\Support\Demo;

use RuntimeException;

/**
 * O gerador da demonstração recusou-se a escrever: a ligação não é a SQLite em
 * memória que ele próprio criou. Nunca se apanha para seguir em frente.
 */
class DemoGeneratorRefused extends RuntimeException
{
    public static function notTheGeneratorConnection(string $connection): self
    {
        return new self(sprintf(
            'O gerador da demonstração só escreve na ligação «%s», criada por ele em memória; recusou «%s».',
            DemoGeneratorConnection::NAME,
            $connection === '' ? '(nenhuma)' : $connection,
        ));
    }

    public static function notInMemory(string $connection): self
    {
        return new self(sprintf(
            'A ligação «%s» não é uma SQLite em memória; o gerador da demonstração recusou-se a escrever.',
            $connection,
        ));
    }
}
