<?php

namespace App\Enums;

/**
 * Quanto o professor quer ver o «Lápis». Sem escolha (NULL) é «Discreta»; «Desligada» só por
 * escolha expressa, que se preserva.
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
