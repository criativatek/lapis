<?php

namespace App\Services\Reporting\Narrative;

/**
 * A NOTA DOS REGISTOS QUE NÃO PERTENCEM A NENHUM PERÍODO (V1).
 *
 * Um relatório de período lê os registos pela data da ocorrência. O que foi registado numa
 * interrupção letiva, ou antes do início do primeiro período, não cabe em nenhum período: seria
 * enganador deixá-lo desaparecer sem uma palavra. A frase diz quantos são e porquê, e não conclui
 * nada sobre eles. Com zero, não se diz nada.
 */
final class OutsidePeriods
{
    public static function sentence(mixed $count): ?string
    {
        $number = is_numeric($count) ? (int) $count : 0;

        if ($number <= 0) {
            return null;
        }

        return Phrase::sentence(
            $number === 1 ? 'Não entra neste relatório' : 'Não entram neste relatório',
            Phrase::records($number),
            'com data fora dos períodos letivos (por exemplo, numa interrupção letiva),',
            $number === 1 ? 'por não pertencer a nenhum período' : 'por não pertencerem a nenhum período',
        );
    }
}
