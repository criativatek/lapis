<?php

namespace App\Services\HigherEducation\StudentList;

enum ListDelimiter: string
{
    case Tab = 'tab';
    case Semicolon = 'semicolon';
    case Comma = 'comma';
    /** Sem separador: cada linha é uma única célula. */
    case None = 'none';

    public function character(): ?string
    {
        return match ($this) {
            self::Tab => "\t",
            self::Semicolon => ';',
            self::Comma => ',',
            self::None => null,
        };
    }
}
