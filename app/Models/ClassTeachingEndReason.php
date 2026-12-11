<?php

namespace App\Models;

/**
 * Porque terminou um período de responsabilidade por uma turma (`class_teaching_periods`).
 * Lista fechada, com CHECK na base de dados.
 *
 * Não existe «turma eliminada»: a eliminação definitiva de uma turma leva o histórico dela em
 * cascata, como leva `class_teachers`.
 */
enum ClassTeachingEndReason: string
{
    /** A pessoa saiu da organização. */
    case MemberLeft = 'member_left';

    /** O responsável removeu a pessoa da organização. */
    case MemberRemoved = 'member_removed';

    /** O papel na turma mudou: este período terminou e outro começou. */
    case RoleChanged = 'role_changed';

    /** A ligação foi removida sem que o caminho dissesse porquê. */
    case Other = 'other';
}
