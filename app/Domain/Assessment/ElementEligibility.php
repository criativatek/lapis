<?php

namespace App\Domain\Assessment;

use DateTimeInterface;

/**
 * «Este elemento é deste aluno?» — a pergunta (A) da regra das duas
 * perguntas, decidida pela data DO PRÓPRIO elemento (§11.4).
 *
 * Função pura: sem Eloquent, sem base de dados e sem tenant. Recebe valores
 * simples, para que o adaptador do motor (`ClassResultsCalculator`) e quem
 * precise da mesma resposta com dados em memória perguntem ao mesmo sítio.
 * O motor (`CalculationEngine`) nunca vê datas: recebe só o booleano
 * `ScoreInput::$eligible` que sai daqui.
 *
 * Um elemento aplica-se a uma inscrição quando, à data em que foi aplicado:
 *  - a inscrição já tinha começado (`enrolledOn` ≤ `appliedOn`);
 *  - a inscrição ainda não tinha terminado (`leftOn` nulo ou ≥ `appliedOn`);
 *  - o aluno frequentava a disciplina: nenhuma janela de não frequência em
 *    vigor nessa data (ver `wasAttendingOn()`).
 *
 * Não decide se o INSTRUMENTO conta (marcado «conta», não diagnóstico, estado
 * que entra no cálculo): isso é `InstrumentEligibility`, uma pergunta sobre o
 * instrumento e não sobre o aluno, aplicada antes, ao escolher os instrumentos.
 */
final class ElementEligibility
{
    /**
     * @param  iterable<array{from: string, until: ?string}>  $nonAttendanceWindows  as janelas de não frequência DESTA inscrição, com datas `Y-m-d`
     */
    public static function appliesTo(
        DateTimeInterface $enrolledOn,
        ?DateTimeInterface $leftOn,
        iterable $nonAttendanceWindows,
        DateTimeInterface $appliedOn,
    ): bool {
        return $enrolledOn <= $appliedOn
            && ($leftOn === null || $leftOn >= $appliedOn)
            && self::wasAttendingOn($nonAttendanceWindows, $appliedOn->format('Y-m-d'));
    }

    /**
     * SEM JANELA EM VIGOR NESSA DATA = A FREQUENTAR NESSA DATA. Uma janela está
     * em vigor quando começou até essa data e não tinha terminado antes dela
     * (`until` nulo = ainda aberta). As datas comparam-se como texto `Y-m-d`.
     *
     * @param  iterable<array{from: string, until: ?string}>  $nonAttendanceWindows
     */
    public static function wasAttendingOn(iterable $nonAttendanceWindows, string $on): bool
    {
        foreach ($nonAttendanceWindows as $window) {
            if ($window['from'] > $on) {
                continue;
            }

            if ($window['until'] === null || $window['until'] >= $on) {
                return false;
            }
        }

        return true;
    }
}
