<?php

namespace App\Models;

/**
 * O estado de um encerramento de conta que ficou pendente por um ficheiro que não saiu.
 *
 * `pending`: o encerramento definitivo não foi concluído; a conta continua bloqueada e o
 * agendamento volta a tentar. `resolved`: uma tentativa seguinte eliminou os ficheiros e concluiu
 * o encerramento; falta a confirmação no Backoffice. `confirmed`: alguém da plataforma confirmou
 * a resolução. Só se avança, nunca se recua.
 */
enum AccountClosureIncidentStatus: string
{
    case Pending = 'pending';
    case Resolved = 'resolved';
    case Confirmed = 'confirmed';

    public function label(): string
    {
        return match ($this) {
            self::Pending => __('Pendente'),
            self::Resolved => __('Resolvido, por confirmar'),
            self::Confirmed => __('Resolução confirmada'),
        };
    }
}
