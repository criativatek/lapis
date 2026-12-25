<?php

namespace App\Models;

/**
 * O fecho do ambiente «Marcador»: o atual ou uma das duas variantes.
 */
enum ClassroomMarkerClosing: string
{
    case Atual = 'atual';
    case A = 'a';
    case B = 'b';
}
