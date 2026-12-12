<?php

namespace App\Models;

/**
 * De que tipo é a ligação que uma substituição explica (`class_substitutions.kind`).
 */
enum ClassSubstitutionKind: string
{
    /** Substituição temporária: leciona a turma enquanto o titular está ausente. */
    case Temporary = 'temporary';

    /** Passagem de testemunho: o anterior titular consulta a turma por um período delimitado. */
    case Handover = 'handover';

    /** O papel em `class_teachers` que este tipo usa — papéis que já existem, nenhum novo. */
    public function role(): string
    {
        return match ($this) {
            self::Temporary => 'co_teacher',
            self::Handover => 'observer',
        };
    }
}
