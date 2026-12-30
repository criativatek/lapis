<?php

namespace App\Models;

/**
 * De onde veio a estrutura de um elemento copiado de uma partilha (InstrumentOrigin).
 */
enum InstrumentOriginType: string
{
    /** De um colega da mesma escola (MaterialShare): a versão atual, enquanto a partilha vale. */
    case MaterialShare = 'material_share';

    /** De outro utilizador do Lapispro (CrossAccountShare): a fotografia do envio. */
    case CrossAccountShare = 'cross_account_share';
}
