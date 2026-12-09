<?php

namespace App\Models;

/**
 * A presença de UM aluno numa sessão de apoio que se realizou (E13, EE09).
 */
enum SessionPresence: string
{
    case Present = 'present';
    case Absent = 'absent';
    case Partial = 'partial';

    public function label(): string
    {
        return match ($this) {
            self::Present => 'Presente',
            self::Absent => 'Ausente',
            self::Partial => 'Presença parcial',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $presence): string => $presence->value, self::cases());
    }
}
