<?php

namespace App\Services\Assessment;

use App\Domain\Assessment\Bc;
use App\Domain\Assessment\CalculationEngine;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\ResultState;
use App\Models\StudentItemScore;
use App\Services\Assessment\Analysis\InstrumentResultsContext;

/**
 * Os pontos que contam e o denominador efetivo de cada aluno num elemento, para a percentagem
 * POR PONTOS que «Avaliações» e a grelha mostram. O cliente só divide um pelo outro.
 *
 * - `counted`: os pontos lançados mais o ajuste da regra do bónus (BonusSummary::adjustment);
 *   null quando nada está classificado.
 * - `possible`: a cotação das questões sem bónus que o motor põe no denominador — as classificadas
 *   e, segundo a regra de faltas do perfil, as faltas que contam como zero.
 * - `groups`: o mesmo por grupo de questões, só com a soma das células (sem ajuste: o limite do
 *   bónus é por domínio, não por grupo).
 *
 * Não é o resultado ponderado por domínio (esse é o do motor). Não altera nenhuma regra: o
 * tratamento de cada estado é perguntado ao próprio CalculationEngine.
 */
class InstrumentPointsSummary
{
    /**
     * @param  iterable<int, StudentItemScore>  $scores  as células do elemento
     * @param  InstrumentResultsContext|null  $results  só faz falta quando há questões de bónus
     * @return array<int, array{counted: float|null, possible: float, groups: array<int, array{counted: float|null, possible: float}>}> por inscrição; sem células, sem entrada
     */
    public function forInstrument(Instrument $instrument, iterable $scores, ?InstrumentResultsContext $results = null): array
    {
        $instrument->loadMissing(['items', 'schoolClass.profileVersion']);

        $items = $instrument->items->keyBy('id');
        $absenceMode = $instrument->schoolClass->profileVersion->absence_mode ?? 'exclude_all_warn';
        $engine = new class extends CalculationEngine
        {
            public function treatment(ResultState $state, string $absenceMode): string
            {
                return $this->treatmentFor($state, $absenceMode);
            }
        };

        $sums = [];

        foreach ($scores as $score) {
            /** @var InstrumentItem|null $item */
            $item = $items->get($score->instrument_item_id);

            if ($item === null) {
                continue;
            }

            $enrollmentId = (int) $score->enrollment_id;
            $groupId = (int) $item->instrument_group_id;
            $sums[$enrollmentId] ??= ['total' => $this->emptySum(), 'groups' => []];
            $sums[$enrollmentId]['groups'][$groupId] ??= $this->emptySum();

            $treatment = $engine->treatment($score->result_state, $absenceMode);

            if ($treatment === 'exclude' || ($treatment === 'value' && $score->points_earned === null)) {
                continue;
            }

            $earned = $treatment === 'value' ? Bc::of((string) $score->points_earned) : null;
            $possible = $item->is_bonus ? '0' : Bc::of((string) ($item->points_possible ?? '0'));

            $sums[$enrollmentId]['total'] = $this->addTo($sums[$enrollmentId]['total'], $earned, $possible);
            $sums[$enrollmentId]['groups'][$groupId] = $this->addTo($sums[$enrollmentId]['groups'][$groupId], $earned, $possible);
        }

        $summaries = [];

        foreach ($sums as $enrollmentId => $sum) {
            $adjustment = Bc::of($results?->bonusSummaryFor($enrollmentId)['adjustment'] ?? '0');

            $summaries[$enrollmentId] = $this->figure($sum['total'], $adjustment) + [
                'groups' => array_map(fn (array $group): array => $this->figure($group), $sum['groups']),
            ];
        }

        return $summaries;
    }

    /**
     * @return array{earned: numeric-string, possible: numeric-string, assessed: bool}
     */
    private function emptySum(): array
    {
        return ['earned' => '0', 'possible' => '0', 'assessed' => false];
    }

    /**
     * @param  array{earned: numeric-string, possible: numeric-string, assessed: bool}  $sum
     * @param  numeric-string|null  $earned  null: falta contada como zero (só entra no denominador)
     * @param  numeric-string  $possible
     * @return array{earned: numeric-string, possible: numeric-string, assessed: bool}
     */
    private function addTo(array $sum, ?string $earned, string $possible): array
    {
        return [
            'earned' => Bc::add($sum['earned'], $earned ?? '0'),
            'possible' => Bc::add($sum['possible'], $possible),
            'assessed' => $sum['assessed'] || $earned !== null,
        ];
    }

    /**
     * @param  array{earned: numeric-string, possible: numeric-string, assessed: bool}  $sum
     * @param  numeric-string  $adjustment
     * @return array{counted: float|null, possible: float}
     */
    private function figure(array $sum, string $adjustment = '0'): array
    {
        return [
            'counted' => $sum['assessed'] ? (float) Bc::add($sum['earned'], $adjustment) : null,
            'possible' => (float) $sum['possible'],
        ];
    }
}
