<?php

namespace App\Models;

/**
 * Porque começou um período de responsabilidade por uma turma (`class_teaching_periods`).
 * Lista fechada, com CHECK na base de dados.
 */
enum ClassTeachingStartReason: string
{
    /** A turma foi criada por esta pessoa. */
    case ClassCreated = 'class_created';

    /** O responsável da organização atribuiu-lhe uma turma que estava sem professor. */
    case Assigned = 'assigned';

    /** A turma entrou pelo restauro de uma cópia pessoal. */
    case Restored = 'restored';

    /** O papel na turma mudou: o período anterior terminou e este começou. */
    case RoleChanged = 'role_changed';

    /** Começou a substituir o titular, que mantém a titularidade (substituição temporária). */
    case Substitution = 'substitution';

    /** Recebeu a titularidade da turma, por decisão do responsável da organização. */
    case OwnershipTransfer = 'ownership_transfer';

    /** Deixou de ser titular e ficou com acesso de consulta, para a passagem de testemunho. */
    case Handover = 'handover';

    /** A ligação já existia quando o histórico passou a ser guardado. */
    case Backfilled = 'backfilled';

    /** A ligação foi criada sem que o caminho dissesse porquê. */
    case Other = 'other';

    /** Como o responsável da organização lê esta razão no histórico da turma. */
    public function label(): string
    {
        return match ($this) {
            self::ClassCreated => 'Criou a turma',
            self::Assigned => 'Turma atribuída pelo responsável',
            self::Restored => 'Turma restaurada de uma cópia',
            self::RoleChanged => 'Mudança de papel',
            self::Substitution => 'Início de substituição',
            self::OwnershipTransfer => 'Recebeu a titularidade',
            self::Handover => 'Passagem de testemunho',
            self::Backfilled => 'Já estava na turma quando o histórico começou',
            self::Other => 'Ligação à turma',
        };
    }
}
