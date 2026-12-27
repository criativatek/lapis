<?php

namespace App\Services\Assessment;

use App\Domain\Assessment\Bc;
use App\Domain\Assessment\CalculationEngine;
use App\Domain\Assessment\CalculationOutcome;
use App\Domain\Assessment\NotApplicableReason;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\ResultState;
use App\Models\StudentItemScore;
use App\Services\Assessment\Analysis\InstrumentResultsContext;

/**
 * A CLASSIFICAÇÃO DE UM ELEMENTO DE AVALIAÇÃO — a fonte única (docs/adr/0022).
 *
 * A classificação de um elemento por pontos é o desempenho efetivamente demonstrado nele:
 * a pontuação obtida sobre a cotação total aplicável, × 100 (DEC-RESP-20261227-S). É o que a
 * grelha, «Avaliações», «Resultados», o PDF e o Excel da grelha, o acompanhamento individual e
 * o Quadro Síntese mostram como resultado do elemento. NÃO é a média ponderada dos domínios:
 * essa depende dos pesos do perfil, é um indicador complementar (secundário na grelha) e é a
 * regra legítima da avaliação periódica (pauta, acumulado), que continua no CalculationEngine.
 *
 * - `counted`: os pontos lançados mais o ajuste da regra do bónus (BonusSummary::adjustment);
 *   null quando nada está classificado.
 * - `possible`: a cotação das questões sem bónus que o motor põe no denominador — as classificadas
 *   e, segundo a regra de faltas do perfil, as faltas que contam como zero. «Não aplicável»,
 *   dispensada, anulada, por avaliar e em revisão ficam fora. Um bónus sozinho, sem denominador,
 *   não conta nada (`counted` null). Cada questão conta uma vez, esteja associada a um, a vários
 *   ou a nenhum domínio.
 * - `percent_exact`: `counted / possible × 100`, em DECIMAL, no valor canónico do motor
 *   (CalculationEngine::canonical — seis casas, sem arredondamento pedagógico). É com ele que se
 *   decidem a menção e a cor. `counted_exact` e `possible_exact` são as mesmas parcelas, exatas.
 * - `partial`: ainda há questões normais por avaliar ou em revisão; o valor é sobre o que já foi
 *   corrigido.
 * - `absent`: ausência integral — faltou a todas as questões normais aplicáveis (ver
 *   InstrumentCompleteness::isFullAbsence). É a participação; o número é à parte: 0 quando as faltas contam como zero
 *   (com ou sem bónus), null quando não contam.
 * - `applies` false: o elemento não é deste aluno (InstrumentCompleteness::covers: datas e janelas de não
 *   frequência, §11.4). Não leva valores; `not_applicable_reason` diz porquê (NotApplicableReason:
 *   `late_entry`, `left`, `not_attending`) e `not_attending` continua a dizer se foi por não frequência.
 * - `groups`: o mesmo por grupo de questões, só com a soma das células (sem ajuste: o limite do
 *   bónus é por domínio, não por grupo).
 *
 * Não altera nenhuma regra: o tratamento de cada estado é perguntado ao próprio CalculationEngine.
 *
 * @phpstan-type PointsFigure array{counted: float|null, possible: float, counted_exact: numeric-string|null, possible_exact: numeric-string, percent_exact: numeric-string|null}
 */
class InstrumentPointsSummary
{
    /**
     * @param  iterable<int, Enrollment>  $enrollments  as inscrições que a página mostra
     * @param  iterable<int, StudentItemScore>  $scores  as células do elemento
     * @param  InstrumentResultsContext|null  $results  só faz falta quando há questões de bónus
     * @param  list<int>|null  $profileDomainIds  os domínios da versão do perfil da turma, para deixar de fora as
     *                                            questões de domínios retirados (`countsForElement`); null: todas
     *                                            as questões (a grelha e «Avaliações», como sempre somaram)
     * @return array<int, array<string, mixed>> por inscrição; abrangida e sem células, sem entrada
     */
    public function forInstrument(Instrument $instrument, iterable $enrollments, iterable $scores, ?InstrumentResultsContext $results = null, ?array $profileDomainIds = null): array
    {
        return $this->summaries(
            $instrument,
            $enrollments,
            $scores,
            fn (int $enrollmentId): string => Bc::of((string) ($results?->bonusSummaryFor($enrollmentId)['adjustment'] ?? '0')),
            $profileDomainIds,
        );
    }

    /**
     * O mesmo, com o ajuste do bónus lido de resultados do motor que quem chama já tem
     * (um por inscrição, calculados SÓ sobre este elemento).
     *
     * @param  iterable<int, Enrollment>  $enrollments
     * @param  iterable<int, StudentItemScore>  $scores
     * @param  array<int, CalculationOutcome>  $outcomes  por inscrição
     * @param  list<int>|null  $profileDomainIds  ver forInstrument()
     * @return array<int, array<string, mixed>>
     */
    public function forInstrumentWithOutcomes(Instrument $instrument, iterable $enrollments, iterable $scores, array $outcomes, ?array $profileDomainIds = null): array
    {
        return $this->summaries(
            $instrument,
            $enrollments,
            $scores,
            fn (int $enrollmentId): string => self::bonusAdjustment($outcomes[$enrollmentId] ?? null),
            $profileDomainIds,
        );
    }

    /**
     * SE AS QUESTÕES DE UM DOMÍNIO RETIRADO DA VERSÃO DO PERFIL CONTAM PARA A CLASSIFICAÇÃO DO ELEMENTO.
     *
     * Decisão da coordenação (27/12/2026), até o responsável decidir: CONTAM. A classificação do elemento
     * soma todas as questões aplicáveis, como a grelha sempre somou, e por isso é o mesmo número em todas
     * as superfícies. A decisão 9.6 do domain-model continua a valer, sem alteração, no cálculo do período
     * (desempenho por domínio, pauta, acumulado): lá um domínio retirado nunca regressa.
     *
     * Todas as superfícies passam por aqui (grelha, «Avaliações», Resultados, PDF, Excel, Quadro Síntese,
     * acompanhamento, «Neste elemento»): inverter a decisão muda o número em todas ao mesmo tempo.
     * ATENÇÃO, para quem a inverter: com `false` fica por resolver (2.ª revisão, 27/12/2026) — o ajuste do
     * bónus de um domínio retirado (BonusSummary, `bonus_without_domain`) seria descontado duas vezes; a
     * participação («Faltou») lê todas as questões normais; uma questão repartida entre um domínio atual e
     * um retirado conta inteira; e a «Pontuação obtida» e os subtotais da grelha (somados no cliente, em
     * Grid.vue) e a mesma coluna do PDF continuariam a somar todas as questões. Cada um precisa de uma
     * correção própria antes de mudar este valor.
     */
    public static function includesRemovedDomainQuestions(): bool
    {
        return true;
    }

    /**
     * Uma questão conta para a classificação do elemento se não tem domínio, ou se pelo menos um dos seus
     * domínios está na versão do perfil da turma; uma questão só de domínios retirados conta segundo
     * includesRemovedDomainQuestions(). Sem lista de domínios (null), todas contam.
     *
     * @param  list<int>|null  $profileDomainIds
     */
    public static function countsForElement(InstrumentItem $item, ?array $profileDomainIds): bool
    {
        if ($profileDomainIds === null || self::includesRemovedDomainQuestions()) {
            return true;
        }

        $allocated = $item->domainAllocations->pluck('domain_id')->map(fn ($id): int => (int) $id)->all();

        return $allocated === [] || array_intersect($allocated, $profileDomainIds) !== [];
    }

    /**
     * As questões que contam para a classificação do elemento (countsForElement), pela ordem dada.
     *
     * @param  iterable<int, InstrumentItem>  $items
     * @param  list<int>|null  $profileDomainIds
     * @return list<InstrumentItem>
     */
    public static function elementItems(iterable $items, ?array $profileDomainIds): array
    {
        $kept = [];

        foreach ($items as $item) {
            if (self::countsForElement($item, $profileDomainIds)) {
                $kept[] = $item;
            }
        }

        return $kept;
    }

    /**
     * Os domínios da versão do perfil da turma (com ou sem peso), para countsForElement(); null sem perfil.
     *
     * @return list<int>|null
     */
    public static function profileDomainIdsOf(Instrument $instrument): ?array
    {
        $version = $instrument->schoolClass->profileVersion;

        return $version === null ? null : array_values($version->domains()->pluck('domain_id')->map(fn ($id): int => (int) $id)->all());
    }

    /**
     * O ajuste do bónus de UM aluno NUM elemento, tal como o motor o explicou (null: sem ajuste).
     *
     * @return numeric-string
     */
    public static function bonusAdjustment(?CalculationOutcome $outcome): string
    {
        if ($outcome === null) {
            return '0';
        }

        return Bc::of((string) (BonusSummary::fromExplanation($outcome->explanation)['adjustment'] ?? '0'));
    }

    /**
     * A classificação de UM aluno NUM elemento, sobre as suas células. É a mesma conta de
     * `forInstrument()`, para quem lê um aluno de cada vez (acompanhamento, Quadro Síntese).
     * Quem chama já decidiu que o elemento se aplica ao aluno (datas e frequência).
     *
     * @param  iterable<int, InstrumentItem>  $items
     * @param  array<int, StudentItemScore>  $scoresByItemId  as células deste aluno, por questão
     * @param  numeric-string  $bonusAdjustment  BonusSummary::adjustment, ou '0'
     * @param  list<int>|null  $profileDomainIds  ver forInstrument()
     * @return array{absent: bool, absence_justified: bool, partial: bool, counted: float|null, possible: float, counted_exact: numeric-string|null, possible_exact: numeric-string, percent_exact: numeric-string|null}
     */
    public function figureFor(iterable $items, array $scoresByItemId, string $absenceMode, string $bonusAdjustment = '0', ?array $profileDomainIds = null): array
    {
        $engine = new CalculationEngine;
        $sum = $this->emptySum();
        $normalStates = [];

        foreach (self::elementItems($items, $profileDomainIds) as $item) {
            $score = $scoresByItemId[(int) $item->getKey()] ?? null;
            // Uma célula que não existe está «por avaliar», como no motor.
            $state = $score !== null ? $score->result_state : ResultState::Pending;

            if (! $item->is_bonus) {
                $normalStates[] = $state;
            }

            if ($score === null) {
                continue;
            }

            [$earned, $possible] = $this->cellContribution($engine, $item, $score, $absenceMode) ?? [null, null];

            if ($possible !== null) {
                $sum = $this->addTo($sum, $earned, $possible);
            }
        }

        return $this->studentFigure($sum, $normalStates, $bonusAdjustment);
    }

    /**
     * A FÓRMULA: pontuação obtida / cotação aplicável × 100, no valor canónico do motor. Null
     * sem denominador — uma divisão por zero é um estado, não um zero.
     *
     * @param  numeric-string|null  $counted
     * @param  numeric-string  $possible
     * @return numeric-string|null
     */
    public static function classification(?string $counted, string $possible): ?string
    {
        if ($counted === null || Bc::compare($possible, '0') <= 0) {
            return null;
        }

        return CalculationEngine::canonical(Bc::mul(Bc::div($counted, $possible), '100'));
    }

    /**
     * @param  iterable<int, Enrollment>  $enrollments
     * @param  iterable<int, StudentItemScore>  $scores
     * @param  callable(int): numeric-string  $adjustmentFor
     * @param  list<int>|null  $profileDomainIds
     * @return array<int, array<string, mixed>>
     */
    private function summaries(Instrument $instrument, iterable $enrollments, iterable $scores, callable $adjustmentFor, ?array $profileDomainIds = null): array
    {
        $instrument->loadMissing(['items.domainAllocations', 'schoolClass.profileVersion']);

        $items = collect(self::elementItems($instrument->items, $profileDomainIds))->keyBy('id');
        $absenceMode = $instrument->schoolClass->profileVersion->absence_mode ?? 'exclude_all_warn';
        $engine = new CalculationEngine;

        $enrollments = collect($enrollments);
        $windows = ClassCohort::windowsFor($enrollments->map(fn (Enrollment $enrollment): int => (int) $enrollment->getKey()));
        $summaries = [];

        foreach ($enrollments as $enrollment) {
            $reason = InstrumentCompleteness::notApplicableReason($enrollment, $instrument, $windows);

            if ($reason !== null) {
                $summaries[(int) $enrollment->getKey()] = ['applies' => false, 'not_attending' => $reason === NotApplicableReason::NotAttending, 'not_applicable_reason' => $reason->value, 'absent' => false, 'absence_justified' => false, 'partial' => false, 'counted' => null, 'possible' => 0.0, 'counted_exact' => null, 'possible_exact' => '0', 'percent_exact' => null, 'groups' => []];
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

            [$earned, $possible] = $this->cellContribution($engine, $item, $score, $absenceMode) ?? [null, null];

            if ($possible === null) {
                continue;
            }

            $sums[$enrollmentId]['total'] = $this->addTo($sums[$enrollmentId]['total'], $earned, $possible);
            $sums[$enrollmentId]['groups'][$groupId] = $this->addTo($sums[$enrollmentId]['groups'][$groupId], $earned, $possible);
        }

        foreach ($sums as $enrollmentId => $sum) {
            // Uma célula que não existe está «por avaliar», como no motor.
            $normalStates = array_values($items->reject(fn (InstrumentItem $item): bool => (bool) $item->is_bonus)
                ->map(fn (InstrumentItem $item): ResultState => $states[$enrollmentId][(int) $item->id] ?? ResultState::Pending)
                ->all());

            $summaries[$enrollmentId] = ['applies' => true]
                + $this->studentFigure($sum['total'], $normalStates, $adjustmentFor((int) $enrollmentId))
                + ['groups' => array_map(fn (array $group): array => $this->figure($group), $sum['groups'])];
        }

        return $summaries;
    }

    /**
     * O que uma célula põe no numerador e no denominador; null quando fica fora da fração.
     *
     * @return array{0: numeric-string|null, 1: numeric-string}|null [pontos (null: falta a zero), cotação]
     */
    private function cellContribution(CalculationEngine $engine, InstrumentItem $item, StudentItemScore $score, string $absenceMode): ?array
    {
        $treatment = $engine->treatmentFor($score->result_state, $absenceMode);

        if ($treatment === 'exclude' || ($treatment === 'value' && $score->points_earned === null)) {
            return null;
        }

        $earned = $treatment === 'value' ? Bc::of((string) $score->points_earned) : null;
        $possible = $item->is_bonus ? '0' : Bc::of((string) ($item->points_possible ?? '0'));

        return [$earned, $possible];
    }

    /**
     * @param  array{earned: numeric-string, possible: numeric-string, assessed: bool, zeroed: bool}  $sum
     * @param  list<ResultState>  $normalStates
     * @param  numeric-string  $adjustment
     * @return array{absent: bool, absence_justified: bool, partial: bool, counted: float|null, possible: float, counted_exact: numeric-string|null, possible_exact: numeric-string, percent_exact: numeric-string|null}
     */
    private function studentFigure(array $sum, array $normalStates, string $adjustment): array
    {
        $absent = InstrumentCompleteness::isFullAbsence($normalStates);
        $figure = $this->figure($sum, $adjustment);

        // Ausência integral com faltas a zero: o 0 % do motor, haja ou não bónus lançado.
        if ($absent && Bc::compare($figure['possible_exact'], '0') > 0) {
            $figure['counted'] = 0.0;
            $figure['counted_exact'] = '0';
            $figure['percent_exact'] = self::classification('0', $figure['possible_exact']);
        }

        $open = array_filter($normalStates, fn (ResultState $state): bool => $state === ResultState::Pending || $state === ResultState::UnderReview);

        return [
            'absent' => $absent,
            'absence_justified' => $absent && ! in_array(ResultState::Absent, $normalStates, true),
            // Numa ausência integral não há questões normais por avaliar.
            'partial' => ! $absent && $open !== [] && $figure['counted_exact'] !== null,
        ] + $figure;
    }

    /**
     * @return array{earned: numeric-string, possible: numeric-string, assessed: bool, zeroed: bool}
     */
    private function emptySum(): array
    {
        return ['earned' => '0', 'possible' => '0', 'assessed' => false, 'zeroed' => false];
    }

    /**
     * @param  array{earned: numeric-string, possible: numeric-string, assessed: bool, zeroed: bool}  $sum
     * @param  numeric-string|null  $earned  null: falta contada como zero (só entra no denominador)
     * @param  numeric-string  $possible
     * @return array{earned: numeric-string, possible: numeric-string, assessed: bool, zeroed: bool}
     */
    private function addTo(array $sum, ?string $earned, string $possible): array
    {
        return [
            'earned' => Bc::add($sum['earned'], $earned ?? '0'),
            'possible' => Bc::add($sum['possible'], $possible),
            'assessed' => $sum['assessed'] || $earned !== null,
            'zeroed' => $sum['zeroed'] || $earned === null,
        ];
    }

    /**
     * @param  array{earned: numeric-string, possible: numeric-string, assessed: bool, zeroed: bool}  $sum
     * @param  numeric-string  $adjustment
     * @return array{counted: float|null, possible: float, counted_exact: numeric-string|null, possible_exact: numeric-string, percent_exact: numeric-string|null}
     */
    private function figure(array $sum, string $adjustment = '0'): array
    {
        $hasDenominator = Bc::compare($sum['possible'], '0') > 0;
        // Sem denominador não há nada a contar: um bónus sozinho não é uma correção.
        $counted = $sum['assessed'] && $hasDenominator ? Bc::add($sum['earned'], $adjustment) : null;
        // A classificação também existe quando só há faltas que contam como zero (e o resto por
        // avaliar): 0 sobre essa cotação, parcial — como no motor. `counted`, o que a grelha e
        // «Avaliações» dividem, continua a dizer que nada foi classificado.
        $decided = $counted ?? ($sum['zeroed'] && $hasDenominator ? Bc::add($sum['earned'], $adjustment) : null);

        return [
            'counted' => $counted === null ? null : (float) $counted,
            'possible' => (float) $sum['possible'],
            'counted_exact' => $decided === null ? null : Bc::truncate($decided, 4),
            'possible_exact' => Bc::truncate($sum['possible'], 4),
            'percent_exact' => self::classification($decided, $sum['possible']),
        ];
    }
}
