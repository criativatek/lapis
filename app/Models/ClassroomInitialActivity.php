<?php

namespace App\Models;

/**
 * O que a Sala de Aula mostra ao abrir (`nenhuma` = o ecrã inicial sem atividade).
 */
enum ClassroomInitialActivity: string
{
    case Leitura = 'leitura';
    case Autonomo = 'autonomo';
    case Personalizada = 'personalizada';
    case Temporizador = 'temporizador';
    case Nenhuma = 'nenhuma';
}
