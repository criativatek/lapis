<?php

namespace App\Models;

/**
 * Uma só versão de cada cadeia é válida; as outras ficaram substituídas por uma
 * retificação — ou, se a válida foi anulada, a cadeia fica sem versão em vigor.
 */
enum AssessmentMomentStatus: string
{
    case Valid = 'valid';
    case Superseded = 'superseded';
    case Annulled = 'annulled';

    public function label(): string
    {
        return match ($this) {
            self::Valid => 'válida',
            self::Superseded => 'substituída',
            self::Annulled => 'anulada',
        };
    }
}
