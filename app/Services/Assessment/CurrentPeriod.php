<?php

namespace App\Services\Assessment;

use App\Models\AcademicPeriod;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * O PERÍODO EM QUE O PROFESSOR ESTÁ — a resposta única a «que período abrir
 * quando ninguém escolheu nenhum».
 *
 * Resultados, Classificações e Pauta abriam sempre o primeiro período do ano:
 * quem entrava em fevereiro caía no 1.º semestre, fechado há semanas. A regra,
 * pela data e só por ela:
 *
 *  1. o período que contém hoje (se dois se sobrepõem, o primeiro da sequência
 *     — a mesma convenção de `AssessmentPeriodTimeline::periodOn()`);
 *  2. senão, o último já iniciado (uma pausa entre períodos, ou o fim do ano);
 *  3. senão, o primeiro (o ano ainda não começou).
 *
 * UMA ESCOLHA EXPLÍCITA PREVALECE: isto só responde quando o pedido não traz
 * período. Não toca em cálculo nenhum — escolhe qual dos períodos se mostra.
 */
final class CurrentPeriod
{
    /**
     * @param  Collection<int, AcademicPeriod>  $periods  ordenados por sequência
     */
    public static function among(Collection $periods, ?CarbonInterface $today = null): ?AcademicPeriod
    {
        if ($periods->isEmpty()) {
            return null;
        }

        $day = ($today ?? now())->format('Y-m-d');

        $containing = $periods->first(
            fn (AcademicPeriod $period): bool => $period->starts_on->format('Y-m-d') <= $day && $day <= $period->ends_on->format('Y-m-d'),
        );

        if ($containing !== null) {
            return $containing;
        }

        $started = $periods->filter(fn (AcademicPeriod $period): bool => $period->starts_on->format('Y-m-d') <= $day);

        return $started->isNotEmpty() ? $started->last() : $periods->first();
    }
}
