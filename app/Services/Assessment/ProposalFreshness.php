<?php

namespace App\Services\Assessment;

use App\Domain\Assessment\Bc;

/**
 * A PROPOSTA GUARDADA AINDA CORRESPONDE AOS DADOS DE HOJE? — a regra, num só sítio.
 *
 * A Pauta, a grelha de Resultados e as Classificações mostram todas, ao lado
 * de uma proposta já guardada, a que os dados de hoje produzem. A comparação é
 * a MESMA que `ConfirmClassification::matchesProposal()` faz antes de deixar
 * confirmar: é por isso que tem de existir uma só, e que o professor fica a
 * saber antes de clicar, e não pela mensagem de erro depois.
 *
 * SEM UMA DAS DUAS METADES NÃO HÁ DESACORDO A AFIRMAR: uma linha aberta sem
 * proposta não está desatualizada, está por propor.
 */
final class ProposalFreshness
{
    public static function isStale(string|int|float|null $stored, string|int|float|null $current): bool
    {
        return $stored !== null
            && $current !== null
            && Bc::compare(Bc::of((string) $stored), Bc::of((string) $current)) !== 0;
    }
}
