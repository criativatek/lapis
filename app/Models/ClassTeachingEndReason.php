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

    /** A substituição terminou: por decisão do responsável, do substituto, ou por chegar o fim efetivo. */
    case SubstitutionEnded = 'substitution_ended';

    /** Deixou de ser titular: a titularidade passou a outra pessoa. */
    case OwnershipTransfer = 'ownership_transfer';

    /** O acesso de consulta para a passagem de testemunho terminou. */
    case HandoverEnded = 'handover_ended';

    /** A ligação foi removida sem que o caminho dissesse porquê. */
    case Other = 'other';

    /** Como o responsável da organização lê esta razão no histórico da turma. */
    public function label(): string
    {
        return match ($this) {
            self::MemberLeft => 'Saiu da organização',
            self::MemberRemoved => 'Foi removido(a) da organização',
            self::RoleChanged => 'Mudança de papel',
            self::SubstitutionEnded => 'Fim da substituição',
            self::OwnershipTransfer => 'A titularidade passou a outra pessoa',
            self::HandoverEnded => 'Fim da passagem de testemunho',
            self::Other => 'Deixou a turma',
        };
    }
}
