<?php

namespace App\Services\Assessment;

use App\Domain\Assessment\Bc;
use App\Domain\Assessment\CalculationOutcome;
use App\Models\AcademicPeriod;
use App\Models\ClassificationScope;
use App\Models\Enrollment;
use App\Models\Scale;
use App\Models\SchoolClass;
use Illuminate\Support\Collection;

/**
 * O RESULTADO QUE FUNDAMENTA A PROPOSTA FORMAL DE UMA UNIDADE — e o único sítio
 * que responde a essa pergunta.
 *
 * A REGRA, POR INTEIRO (decisão permanente de 2026-12-21, product-direction
 * §3.10). A avaliação é sempre contínua: a proposta de uma unidade formal que
 * tem pelo menos uma unidade anterior é a avaliação contínua ATÉ ESSA UNIDADE —
 * a média ponderada, com os pesos do perfil, dos resultados formais da própria
 * unidade e das anteriores. Só a PRIMEIRA unidade propõe a partir de si própria,
 * porque a sua avaliação contínua é ela mesma.
 *
 *      1.º semestre   →  proposta da banda do 1.º semestre
 *      2.º semestre   →  proposta da banda de (1.º × peso + 2.º × peso)
 *
 *      P1             →  proposta da banda da própria unidade
 *      P2             →  proposta da banda de (P1 × peso + P2 × peso)
 *      P3             →  proposta da banda de (P1 + P2 + P3, ponderados)
 *
 * SEM DUPLA CONTAGEM. A ponderação incide sobre o resultado FORMAL de cada
 * unidade (`ClassResultsCalculator::forPeriod`), nunca sobre médias já
 * acumuladas: P2 não é «média(P1, acumulado até P2)». As unidades POSTERIORES à
 * que se propõe nunca entram — a informação que conta é a disponível à data
 * dessa unidade —, mas os pesos são sempre os da configuração inteira do perfil.
 *
 * O RESULTADO ESTANQUE DA UNIDADE NÃO DESAPARECE, e não é isso que aqui se
 * decide: continua a ser calculado pelo motor, continua a ser o que a Pauta
 * mostra na coluna «Quant.», e continua a ser com ele que se lê evolução de um
 * semestre para o outro. O que muda é apenas de que número nasce a PROPOSTA que
 * acompanha a decisão formal. O âmbito ACUMULADO não muda.
 *
 * PORQUE É UM SÍTIO SÓ. Quem escreve a proposta (`ProposeClassifications`) e
 * quem a valida antes de a deixar confirmar (`ConfirmClassification`) têm de
 * partir do mesmo número. Enquanto cada um chamava `ClassResultsCalculator`
 * por sua conta, isso era verdade por coincidência; com a regra acima passaria
 * a ser falso no dia em que só um deles a aplicasse — e o sintoma seria uma
 * proposta que o serviço recusa confirmar por «desatualizada», sem nada estar
 * desatualizado. Por isso os dois entram por aqui, e a forma devolvida é
 * exatamente a de `ClassResultsCalculator::forScope`.
 *
 * NADA AQUI INVENTA ARITMÉTICA. A média é a de `ContinuousAssessment`, que é o
 * motor canónico dessa leitura e continua intocado; o resultado de cada unidade
 * é o de `ClassResultsCalculator`, que também. Esta classe só escolhe qual dos
 * dois fundamenta a proposta, e junta o resultado numa forma que quem já lia o
 * calculador reconhece sem mudar.
 */
class FormalProposalBasis
{
    public function __construct(
        protected ClassResultsCalculator $calculator,
        protected ContinuousAssessment $continuous,
        protected ScaleProposalResolver $proposals,
    ) {}

    /**
     * As linhas de que a proposta desta unidade nasce, na forma que
     * `ClassResultsCalculator::forScope` sempre devolveu.
     *
     * @return list<array{enrollment: Enrollment, outcome: CalculationOutcome}>
     */
    public function forScope(
        SchoolClass $class,
        AcademicPeriod $period,
        ClassificationScope $scope = ClassificationScope::Period,
    ): array {
        return $this->forRows($class, $period, $scope, $this->calculator->forScope($class, $period, $scope));
    }

    /**
     * O mesmo, para quem JÁ TEM as linhas desta unidade calculadas.
     *
     * A Pauta calcula-as para desenhar a grelha e precisa depois de saber de que
     * número nasce a proposta. Pedir-lhe que entre por `forScope()` faria o motor
     * correr uma segunda vez sobre a mesma unidade para devolver o mesmo
     * resultado — e uma segunda passagem é sempre uma oportunidade de as duas
     * darem números diferentes.
     *
     * @param  list<array{enrollment: Enrollment, outcome: CalculationOutcome}>  $rows
     * @return list<array{enrollment: Enrollment, outcome: CalculationOutcome}>
     */
    public function forRows(
        SchoolClass $class,
        AcademicPeriod $period,
        ClassificationScope $scope,
        array $rows,
    ): array {
        // O ÂMBITO ACUMULADO JÁ É UMA LEITURA DO ANO — reprocessa os elementos
        // brutos do ano inteiro — e não tem por isso nada a ganhar em ser
        // substituído por uma média de médias. Só o âmbito de PERÍODO, e só numa
        // unidade com alguma unidade anterior, muda de fundamento.
        if ($scope !== ClassificationScope::Period || ! $this->hasEarlierUnit($class, $period)) {
            return $rows;
        }

        return $this->onContinuousAverage($class, $period, $rows);
    }

    /**
     * Esta unidade fecha o ano? — a pergunta sozinha, para quem só precisa dela.
     */
    public function isFinalUnit(SchoolClass $class, AcademicPeriod $period): bool
    {
        return $this->closesTheYear($class, $period);
    }

    /**
     * A proposta desta unidade nasce da avaliação contínua até ela? — verdade em
     * qualquer unidade formal que tenha pelo menos uma anterior, e só então.
     */
    public function isFromContinuous(SchoolClass $class, AcademicPeriod $period): bool
    {
        return $this->hasEarlierUnit($class, $period);
    }

    protected function hasEarlierUnit(SchoolClass $class, AcademicPeriod $period): bool
    {
        return AcademicPeriod::query()
            ->where('academic_year_id', $class->academic_year_id)
            ->where('sequence', '<', $period->sequence)
            ->exists();
    }

    /**
     * Esta unidade é a que fecha o ano desta turma?
     *
     * PELO SERVIDOR, e pela mesma função que a decisão final por domínio já usa
     * (§43): a unidade final é derivada da configuração do ano letivo, nunca
     * aceite de quem faz o pedido. Duas respostas diferentes à mesma pergunta
     * poriam a proposta a mudar de fundamento consoante o caminho por onde se
     * chegasse até ela.
     */
    protected function closesTheYear(SchoolClass $class, AcademicPeriod $period): bool
    {
        $final = ContinuousAssessment::finalUnitOf($class);

        return $final !== null && (int) $final->getKey() === (int) $period->getKey();
    }

    /**
     * As mesmas linhas, com a proposta reassente na média contínua até esta unidade.
     *
     * O QUE SE SUBSTITUI E O QUE FICA. Substitui-se o valor de que a proposta
     * nasce — `normalizedValue`, `proposedValue` e a banda. Fica tudo o resto do
     * que o motor apurou para esta unidade: os domínios, o estado do resultado,
     * o aviso de cobertura e a contagem de elementos que contribuíram. Um aluno
     * sem cobertura no último semestre continua a ter o seu aviso, porque isso é
     * uma verdade sobre os dados dele e não sobre a origem da proposta.
     *
     * UMA UNIDADE SEM RESULTADO NÃO É UM ZERO, e a média contínua já respeita
     * isso: quem só tem um semestre feito tem a média desse semestre, não uma
     * média penalizada pelo que não existia para si (§11.4, §13.3).
     *
     * @param  list<array{enrollment: Enrollment, outcome: CalculationOutcome}>  $rows
     * @return list<array{enrollment: Enrollment, outcome: CalculationOutcome}>
     */
    protected function onContinuousAverage(SchoolClass $class, AcademicPeriod $period, array $rows): array
    {
        $periods = $this->formalUnitsOf($class);

        // Sem nenhuma unidade anterior, a média até aqui É esta unidade — e
        // recalculá-la daria o mesmo número por um caminho mais caro.
        if ($periods->count() < 2 || (int) $periods->first()->getKey() === (int) $period->getKey()) {
            return $rows;
        }

        // OS PESOS SÃO OS DA CONFIGURAÇÃO INTEIRA (`$periods`), e só os
        // RESULTADOS são cortados na unidade atual: as posteriores ficam sem
        // resultado, e uma unidade sem resultado nunca conta como zero nem
        // entra no denominador. Passar só o subconjunto mudaria o que
        // `ContinuousAssessment` entende por «pesos declarados».
        $continuous = $this->continuous->for($class, $periods, $this->formalResultsOf($class, $periods, $period, $rows));
        $students = $continuous['students'];
        $included = $periods->filter(fn (AcademicPeriod $unit): bool => (int) $unit->sequence <= (int) $period->sequence)
            ->map(fn (AcademicPeriod $unit): int => (int) $unit->getKey())
            ->values()
            ->all();
        $closesTheYear = $this->closesTheYear($class, $period);

        [$scale, $roundingMode, $roundingScale] = $this->scaleOf($class);

        $rebased = [];

        foreach ($rows as $row) {
            $enrollmentId = (int) $row['enrollment']->getKey();
            $average = $students[$enrollmentId]['normalized_value'] ?? null;

            // Sem média não há nada com que substituir: fica o que o motor
            // apurou para a unidade, tal e qual.
            if ($average === null) {
                $rebased[] = $row;

                continue;
            }

            $rebased[] = [
                'enrollment' => $row['enrollment'],
                'outcome' => $this->outcomeOn($row['outcome'], $average, $scale, $roundingMode, $roundingScale, $students[$enrollmentId], $included, $closesTheYear),
            ];
        }

        return $rebased;
    }

    /**
     * O outcome da unidade, reassente num valor que não é o dela.
     *
     * A EXPLICAÇÃO É REESCRITA, e tem de ser. É ela que o snapshot congela no
     * momento em que o professor confirma (§13.5), e é dela que sai a resposta a
     * «de onde veio este número» meses depois. Deixar lá a explicação do
     * semestre isolado ao lado de um valor que é a média do ano seria guardar
     * uma justificação que não justifica o que está escrito a seu lado.
     *
     * @param  array<string, mixed>  $continuousForStudent
     * @param  array<int, int>  $included  as unidades até à atual, inclusive
     * @param  'ceil'|'floor'|'half_down'|'half_even'|'half_up'|'none'  $roundingMode
     */
    protected function outcomeOn(
        CalculationOutcome $outcome,
        string $average,
        ?Scale $scale,
        string $roundingMode,
        int $roundingScale,
        array $continuousForStudent,
        array $included,
        bool $closesTheYear,
    ): CalculationOutcome {
        $level = $this->proposals->bandFor($scale, $average);

        return new CalculationOutcome(
            domains: $outcome->domains,
            normalizedValue: $average,
            proposedValue: Bc::round(Bc::of($average), $roundingScale, $roundingMode),
            resultState: $outcome->resultState,
            coverageWarning: $outcome->coverageWarning,
            contributingCount: $outcome->contributingCount,
            scaleLevelId: $level?->id,
            explanation: [
                'basis' => 'continuous_assessment',
                // Dito por palavras, e não só pela chave acima: quem abrir a
                // fotografia daqui a um ano lê a frase, não o nome do campo.
                'summary' => $closesTheYear
                    ? 'A proposta desta unidade é a avaliação contínua final do ano — a média ponderada dos resultados formais de cada unidade —, e não o resultado isolado desta unidade.'
                    : 'A proposta desta unidade é a avaliação contínua até esta unidade — a média ponderada dos resultados formais desta unidade e das anteriores —, e não o resultado isolado desta unidade.',
                'continuous' => [
                    'normalized_value' => $average,
                    'counted_units' => $continuousForStudent['counted_units'] ?? null,
                    // Só as unidades até à atual: as posteriores não existiam à
                    // data desta proposta e não podem aparecer na sua explicação.
                    'units' => array_values(array_map(
                        static fn (array $unit): array => [
                            'period_id' => $unit['period_id'],
                            'label' => $unit['label'],
                            'weight_percent' => $unit['weight_percent'],
                            'normalized_value' => $unit['normalized_value'],
                            'counted' => $unit['counted'],
                        ],
                        array_filter(
                            $continuousForStudent['units'] ?? [],
                            static fn (array $unit): bool => in_array((int) $unit['period_id'], $included, true),
                        ),
                    )),
                ],
                // O retrato isolado da unidade não se perde: continua aqui,
                // nomeado como o que é, para que a leitura de evolução continue
                // possível a partir da própria fotografia.
                'standalone_unit' => [
                    'normalized_value' => $outcome->normalizedValue,
                    'proposed_value' => $outcome->proposedValue,
                    'scale_level_id' => $outcome->scaleLevelId,
                    'explanation' => $outcome->explanation,
                ],
            ],
        );
    }

    /**
     * As unidades formais do ano, por ordem — a mesma coleção que o Quadro
     * Síntese usa, e pela mesma consulta.
     *
     * @return Collection<int, AcademicPeriod>
     */
    protected function formalUnitsOf(SchoolClass $class): Collection
    {
        return AcademicPeriod::query()
            ->where('academic_year_id', $class->academic_year_id)
            ->orderBy('sequence')
            ->get();
    }

    /**
     * O resultado formal de cada unidade, por aluno — o que a avaliação contínua
     * precisa de receber já calculado.
     *
     * PELO MOTOR, e não pela Pauta. `BuildEvaluationSheet` produziria os mesmos
     * números por cima de uma leitura muito maior (classificações, decisões por
     * domínio, autoavaliações, cobertura), e nada disso entra numa média.
     *
     * A UNIDADE ATUAL NÃO É RECALCULADA. Quem chama já a tem em mãos — é dela
     * que a proposta está a ser reassente — e pedi-la ao motor outra vez seria
     * correr a mesma conta duas vezes no mesmo pedido. Sem isto, abrir o Quadro
     * Síntese passava de 80 para 92 consultas, porque ele abre a pauta de cada
     * unidade e a última mandava recalcular todas.
     *
     * Só as unidades até à atual (inclusive) são calculadas; as posteriores não
     * entram no resultado.
     *
     * @param  Collection<int, AcademicPeriod>  $periods
     * @param  list<array{enrollment: Enrollment, outcome: CalculationOutcome}>  $known  as linhas já calculadas de `$current`
     * @return array<int, array<int, string|null>>
     */
    protected function formalResultsOf(
        SchoolClass $class,
        Collection $periods,
        AcademicPeriod $current,
        array $known,
    ): array {
        $formal = [];

        foreach ($periods as $unit) {
            if ((int) $unit->sequence > (int) $current->sequence) {
                continue;
            }

            $lines = (int) $unit->getKey() === (int) $current->getKey()
                ? $known
                : $this->calculator->forScope($class, $unit, ClassificationScope::Period);

            $row = [];

            foreach ($lines as $line) {
                $row[(int) $line['enrollment']->getKey()] = $line['outcome']->normalizedValue;
            }

            $formal[(int) $unit->getKey()] = $row;
        }

        return $formal;
    }

    /**
     * A escala e a regra de arredondamento do perfil que vigora nesta turma.
     *
     * @return array{0: ?Scale, 1: 'ceil'|'floor'|'half_down'|'half_even'|'half_up'|'none', 2: int}
     */
    protected function scaleOf(SchoolClass $class): array
    {
        $version = $class->profileVersion;

        if ($version === null) {
            return [null, 'half_up', 0];
        }

        // O MESMO `match` DE `ContinuousAssessment::configuration()`, e não um
        // `?? 'half_up'`: um modo desconhecido na coluna tem de cair no mesmo
        // valor nos dois sítios, ou a média e a proposta que dela nasce
        // arredondariam de maneiras diferentes.
        $mode = match ($version->rounding_mode) {
            'half_up', 'half_down', 'half_even', 'ceil', 'floor', 'none' => $version->rounding_mode,
            default => 'half_up',
        };

        return [
            $version->scale()->with('levels')->first(),
            $mode,
            (int) ($version->rounding_scale ?? 0),
        ];
    }
}
