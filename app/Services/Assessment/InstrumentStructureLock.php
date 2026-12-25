<?php

namespace App\Services\Assessment;

use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentStatus;
use App\Models\Instrument;
use App\Models\InstrumentStatus;

/**
 * A cotação de um elemento dado por acabado não muda em silêncio (R7).
 *
 * Numa correção concluída, mudar a cotação, os domínios, o bónus ou as
 * questões mudava o resultado no mesmo instante e o estado continuava
 * «concluída». Agora é preciso reabrir a correção, que é uma ação que o
 * professor já tem; num elemento publicado, que não se reabre, a mudança é
 * recusada. O título, o conteúdo e os critérios de correção continuam livres.
 *
 * NÃO MUDA NENHUMA REGRA DE CÁLCULO, e um momento consolidado não é tocado:
 * guarda o que leu (docs/product-direction.md §3.4). Por isso o momento só
 * acrescenta uma frase à explicação — não impede de reabrir e alterar
 * («a consolidação não impede, por si só, o professor de continuar a
 * trabalhar»).
 */
class InstrumentStructureLock
{
    /**
     * Porque é que a estrutura de cotação não pode mudar agora, em palavras
     * para o professor; null quando pode.
     */
    public function reason(Instrument $instrument): ?string
    {
        $reason = match ($instrument->status) {
            InstrumentStatus::Published => 'Este elemento de avaliação já foi publicado: a cotação, os domínios, o bónus e as questões não podem ser alterados, para não mudar resultados já comunicados. O título, o conteúdo e os critérios de correção continuam editáveis.',
            InstrumentStatus::Completed => 'A correção está concluída: mudar a cotação, os domínios, o bónus ou as questões mudaria os resultados. Para alterar, use primeiro «Reabrir correção», na grelha.',
            default => null,
        };

        if ($reason === null || ! $this->insideAConsolidatedMoment($instrument)) {
            return $reason;
        }

        return $reason.' '.'Há um momento de avaliação consolidado que abrange a data deste elemento: o que ficou guardado nesse momento não muda.';
    }

    private function insideAConsolidatedMoment(Instrument $instrument): bool
    {
        return AssessmentMoment::query()
            ->where('class_id', $instrument->class_id)
            ->where('status', AssessmentMomentStatus::Valid->value)
            ->whereDate('interval_starts_on', '<=', $instrument->applied_on->toDateString())
            ->whereDate('interval_ends_on', '>=', $instrument->applied_on->toDateString())
            ->exists();
    }
}
