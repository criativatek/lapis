<?php

namespace App\Services\Assessment;

use App\Models\AcademicPeriod;
use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentStatus;
use App\Models\ClassificationScope;
use App\Models\Instrument;
use App\Models\InstrumentStatus;
use Illuminate\Support\Collection;

/**
 * A cotação de um elemento dado por acabado não muda em silêncio (R7).
 *
 * Numa correção concluída, mudar o que entra no cálculo — a cotação, os
 * domínios, o bónus, as questões, o período, a data, a finalidade ou se conta
 * para a classificação — mudava o resultado no mesmo instante e o estado
 * continuava «concluída». Agora é preciso reabrir a correção, que é uma ação que
 * o professor já tem; num elemento publicado ou arquivado, que não se reabre, a
 * mudança é recusada (D1, por decidir: corrigir um elemento publicado). O
 * título, o conteúdo e os critérios de correção continuam livres.
 *
 * NÃO MUDA NENHUMA REGRA DE CÁLCULO, e um momento consolidado não é tocado:
 * guarda o que leu (docs/product-direction.md §3.4). Por isso o momento só
 * acrescenta uma frase à explicação — não impede de reabrir e alterar
 * («a consolidação não impede, por si só, o professor de continuar a
 * trabalhar»). Avisar o próprio momento de que a cotação mudou depois é a D2,
 * por decidir.
 */
class InstrumentStructureLock
{
    public function __construct(protected ClassResultsCalculator $calculator) {}

    /**
     * Porque é que a estrutura de cotação não pode mudar agora, em palavras
     * para o professor; null quando pode.
     */
    public function reason(Instrument $instrument): ?string
    {
        $reason = match ($instrument->status) {
            InstrumentStatus::Published => 'Este elemento de avaliação já foi publicado: a cotação, os domínios, o bónus, as questões, o período, a data, a finalidade e a contagem para a classificação não podem ser alterados, para não mudar resultados já comunicados. O título, o conteúdo e os critérios de correção continuam editáveis.',
            InstrumentStatus::Archived => 'Este elemento de avaliação está arquivado: a cotação, os domínios, o bónus, as questões, o período, a data, a finalidade e a contagem para a classificação não podem ser alterados, porque os seus resultados continuam a contar. O título, o conteúdo e os critérios de correção continuam editáveis.',
            InstrumentStatus::Completed => 'A correção está concluída: mudar a cotação, os domínios, o bónus, as questões, o período, a data, a finalidade ou a contagem para a classificação mudaria os resultados. Para alterar, use primeiro «Reabrir correção».',
            default => null,
        };

        if ($reason === null || $this->consolidatedMomentsCovering($instrument)->isEmpty()) {
            return $reason;
        }

        return $reason.' '.'Há um momento de avaliação consolidado que inclui este elemento: o que ficou guardado nesse momento não muda.';
    }

    /** Se o professor pode reabrir a correção para alterar (só uma correção concluída). */
    public function canBeReopened(Instrument $instrument): bool
    {
        return $instrument->status === InstrumentStatus::Completed;
    }

    /**
     * Os momentos consolidados em vigor que leram este elemento: a leitura do
     * período, quando a data cabe no intervalo do momento, e a leitura
     * ACUMULADA, quando o período do elemento é um dos que o acumulado desse
     * momento reúne — um elemento do 1.º período entra no acumulado consolidado
     * no 2.º (T6). Pelo período e pela data do elemento tal como estão agora.
     *
     * @return Collection<int, AssessmentMoment>
     */
    public function consolidatedMomentsCovering(Instrument $instrument): Collection
    {
        $moments = AssessmentMoment::query()
            ->where('class_id', $instrument->class_id)
            ->where('status', AssessmentMomentStatus::Valid->value)
            ->with('academicPeriod')
            ->orderBy('reference_date')
            ->get();

        if ($moments->isEmpty()) {
            return $moments->values();
        }

        $appliedOn = $instrument->applied_on->toDateString();
        $class = $instrument->schoolClass;
        /** @var array<int, list<int>> $periodIdsByMoment */
        $periodIdsByMoment = [];

        return $moments->filter(function (AssessmentMoment $moment) use ($instrument, $appliedOn, $class, &$periodIdsByMoment): bool {
            if ($moment->interval_starts_on->toDateString() <= $appliedOn && $appliedOn <= $moment->interval_ends_on->toDateString()) {
                return true;
            }

            $period = $moment->academicPeriod;

            if ($moment->accumulated_sheet_id === null || ! $period instanceof AcademicPeriod) {
                return false;
            }

            $periodIdsByMoment[$period->id] ??= $this->calculator->periodIdsInScope($class, $period, ClassificationScope::Accumulated);

            return in_array((int) $instrument->academic_period_id, $periodIdsByMoment[$period->id], true);
        })->values();
    }
}
