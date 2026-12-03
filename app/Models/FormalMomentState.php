<?php

namespace App\Models;

/**
 * O ESTADO DE UM MOMENTO FORMAL, derivado do calendário do ano letivo e dos
 * momentos já consolidados (E08, §3.2.2 e §3.2.3).
 *
 * Nada disto é guardado: é uma leitura. A aplicação SUGERE; nunca consolida
 * sozinha por causa do calendário.
 */
enum FormalMomentState: string
{
    /** Existe um momento válido para este momento formal. */
    case Consolidated = 'consolidated';

    /** O momento já chegou e ainda não foi consolidado. */
    case ToConsolidate = 'to_consolidate';

    /** A unidade ainda não chegou a este momento. */
    case NotYet = 'not_yet';

    /** O momento passou sem ser consolidado (um intercalar que ninguém guardou). Sem alarme. */
    case NotDone = 'not_done';

    public function label(): string
    {
        return match ($this) {
            self::Consolidated => 'Consolidado',
            self::ToConsolidate => 'Por consolidar',
            self::NotYet => 'Ainda não chegou',
            self::NotDone => 'Não realizado',
        };
    }
}
