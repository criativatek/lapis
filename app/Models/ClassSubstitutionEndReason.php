<?php

namespace App\Models;

/**
 * Porque terminou uma substituição (`class_substitutions.end_reason`). Lista fechada, com CHECK.
 */
enum ClassSubstitutionEndReason: string
{
    /** O responsável da organização terminou-a. */
    case Ended = 'ended';

    /** A própria pessoa saiu da substituição. */
    case Withdrawn = 'withdrawn';

    /** Chegou o fim efetivo marcado. */
    case Expired = 'expired';

    /** O substituto passou a titular da turma. */
    case BecameOwner = 'became_owner';

    /** A ligação à turma foi removida por outro caminho (a pessoa saiu ou foi removida da organização). */
    case LinkRemoved = 'link_removed';
}
