<?php

namespace App\Services\Assessment;

use App\Domain\Assessment\Analysis\ObservationStatus;
use App\Domain\Assessment\Bc;
use App\Domain\Assessment\CalculationEngine;
use App\Models\Enrollment;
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
 *   Um bónus sozinho, sem denominador, não conta nada (`counted` null).
 * - `absent`: ausência integral — faltou a todas as questões normais aplicáveis (ver
 *   InstrumentCompleteness::isFullAbsence). É a participação; o número é à parte: 0 quando as faltas contam como zero
 *   (com ou sem bónus), null quando não contam.
 * - `applies` false: o elemento não é deste aluno (InstrumentCompleteness::covers: datas e janelas de não
 *   frequência, §11.4). Não leva valores.
 * - `groups`: o mesmo por grupo de questões, só com a soma das células (sem ajuste: o limite do
 *   bónus é por domínio, não por grupo).
 *
 * Não é o resultado ponderado por domínio (esse é o do motor). Não altera nenhuma regra: o
 * tratamento de cada estado é perguntado ao próprio CalculationEngine.
 */
class InstrumentPointsSummary
{
    /**
     * @param  iterable<int, Enrollment>  $enrollments  as inscrições que a página mostra
     * @param  iterable<int, StudentItemScore>  $scores  as células do elemento
     * @param  InstrumentResultsContext|null  $results  só faz falta quando há questões de bónus
     * @return array<int, array{applies: bool, absent: bool, absence_justified: bool, counted: float|null, possible: float, groups: array<int, array{counted: float|null, possible: float}>}> por inscrição; abrangida e sem células, sem entrada
     */
    public function forInstrument(Instrument $instrument, iterable $enrollments, iterable $scores, ?InstrumentResultsContext $results = null): array
    {
        $instrument->loadMissing(['items', 'schoolClass.profileVersion']);

        $items = $instrument->items->keyBy('id');
        $absenceMode = $instrument->schoolClass->profileVersion->absence_mode ?? 'exclude_all_warn';
        $engine = new CalculationEngine;

        $enrollments = collect($enrollments);
        $windows = ClassCohort::windowsFor($enrollments->map(fn (Enrollment $enrollment): int => (int) $enrollment->getKey()));
        $summaries = [];

        foreach ($enrollments as $enrollment) {
            if (! InstrumentCompleteness::covers($enrollment, $instrument, $windows)) {
                $summaries[(int) $enrollment->getKey()] = ['applies' => false, 'absent' => false, 'absence_justified' => false, 'counted' => null, 'possible' => 0.0, 'groups' => []];
            }
        }

        $sums = [];
        $states = [];

        foreach ($scores as $score) {
            /** @var InstrumentItem|null $item */
            $item = $items->get($score->instrument_item_id);

            $enrollmentId = (int) $score->enrollment_id;

            if ($item === null || isset($summaries[$enrollmentId])) {
                continue;
            }

            $groupId = (int) $item->instrument_group_id;
            $states[$enrollmentId][(int) $item->id] = $score->result_state;
            $sums[$enrollmentId] ??= ['total' => $this->emptySum(), 'groups' => []];
            $sums[$enrollmentId]['groups'][$groupId] ??= $this->emptySum();

            $treatment = $engine->treatmentFor($score->result_state, $absenceMode);

            if ($treatment === 'exclude' || ($treatment === 'value' && $score->points_earned === null)) {
                continue;
            }

            $earned = $treatment === 'value' ? Bc::of((string) $score->points_earned) : null;
            $possible = $item->is_bonus ? '0' : Bc::of((string) ($item->points_possible ?? '0'));

            $sums[$enrollmentId]['total'] = $this->addTo($sums[$enrollmentId]['total'], $earned, $possible);
            $sums[$enrollmentId]['groups'][$groupId] = $this->addTo($sums[$enrollmentId]['groups'][$groupId], $earned, $possible);
        }

        foreach ($sums as $enrollmentId => $sum) {
            $adjustment = Bc::of($results?->bonusSummaryFor($enrollmentId)['adjustment'] ?? '0');

            // Uma célula que não existe está «por avaliar», como no motor.
            $normalStates = array_values($items->reject(fn (InstrumentItem $item): bool => (bool) $item->is_bonus)
                ->map(fn (InstrumentItem $item): ResultState => $states[$enrollmentId][(int) $item->id] ?? ResultState::Pending)
                ->all());
            $absent = InstrumentCompleteness::isFullAbsence($normalStates);
            $figure = $this->figure($sum['total'], $adjustment);

            // Ausência integral com faltas a zero: o 0 % do motor, haja ou não bónus lançado.
            if ($absent && $figure['possible'] > 0) {
                $figure['counted'] = 0.0;
            }

            $summaries[$enrollmentId] = [
                'applies' => true,
                'absent' => $absent,
                'absence_justified' => $absent && ! in_array(ResultState::Absent, $normalStates, true),
            ] + $figure + [
                'groups' => array_map(fn (array $group): array => $this->figure($group), $sum['groups']),
            ];
        }

        return $summaries;
    }

    /**
     * Ausência integral com um bónus em branco: a coluna de resultados da grelha não diz «por
     * classificar» ao lado de «Faltou» (B2). Só a grelha; os Resultados e o PDF não mudam.
     *
     * @param  array<int, array<string, mixed>>  $students  as células oficiais da grelha, por inscrição
     * @param  array<int, array{absent: bool, absence_justified: bool}>  $summaries  o resultado de `forInstrument()`
     * @return array<int, array<string, mixed>>
     */
    public function sayAbsenceInResultsColumn(array $students, array $summaries): array
    {
        foreach ($summaries as $enrollmentId => $summary) {
            if ($summary['absent'] && ($students[$enrollmentId]['status'] ?? null) === ObservationStatus::Pending->value) {
                $status = $summary['absence_justified'] ? ObservationStatus::AbsentJustified : ObservationStatus::Absent;
                $students[$enrollmentId]['status'] = $status->value;
                $students[$enrollmentId]['status_label'] = $status->label();
            }
        }

        return $students;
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
            // Sem denominador não há nada a contar: um bónus sozinho não é uma correção.
            'counted' => $sum['assessed'] && Bc::compare($sum['possible'], '0') > 0 ? (float) Bc::add($sum['earned'], $adjustment) : null,
            'possible' => (float) $sum['possible'],
        ];
    }
}
