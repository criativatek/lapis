<?php

namespace App\Enums;

/**
 * Quanto o professor quer ver o «Lápis». Sem escolha é «Desligada».
 */
enum LapisPresence: string
{
    /** Canto, painel de ajuda e acolhimento. */
    case Complete = 'completo';

    /** Só dentro do painel de ajuda. */
    case Discreet = 'discreto';

    /** Sem figura em lado nenhum. */
    case Off = 'desligado';
}
