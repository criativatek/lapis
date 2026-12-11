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

    /** A ligação já existia quando o histórico passou a ser guardado. */
    case Backfilled = 'backfilled';

    /** A ligação foi criada sem que o caminho dissesse porquê. */
    case Other = 'other';
}
