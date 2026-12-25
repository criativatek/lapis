<?php

namespace App\Models;

/**
 * O tipo de um item da Sala de Aula guardado na conta (ClassroomItem).
 *
 * `reading` e `closing` são únicos por pessoa; `phrase` e `activity` têm um máximo por pessoa.
 */
enum ClassroomItemKind: string
{
    case Phrase = 'phrase';
    case Activity = 'activity';
    case Reading = 'reading';
    case Closing = 'closing';

    /** Só pode existir um por pessoa. */
    public function isSingleton(): bool
    {
        return $this === self::Reading || $this === self::Closing;
    }

    /** O máximo por pessoa, ou null quando é único (isSingleton). */
    public function limit(): ?int
    {
        return match ($this) {
            self::Phrase => 200,
            self::Activity => 50,
            self::Reading, self::Closing => null,
        };
    }
}
