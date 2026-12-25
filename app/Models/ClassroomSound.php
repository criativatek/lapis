<?php

namespace App\Models;

/**
 * O som do sinal da Sala de Aula (`nenhum` = sem som).
 */
enum ClassroomSound: string
{
    case Cristal = 'cristal';
    case Campainha = 'campainha';
    case Taca = 'taca';
    case Pagina = 'pagina';
    case Gotas = 'gotas';
    case Nenhum = 'nenhum';
}
