<?php

namespace App\Models;

/** Uma só versão de cada cadeia é válida; as outras ficaram substituídas. */
enum AssessmentMomentStatus: string
{
    case Valid = 'valid';
    case Superseded = 'superseded';

    public function label(): string
    {
        return match ($this) {
            self::Valid => 'válida',
            self::Superseded => 'substituída',
        };
    }
}
