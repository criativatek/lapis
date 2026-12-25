<?php

namespace Tests\Unit\Assessment;

use App\Domain\Assessment\CalculationEngine;
use App\Domain\Assessment\CalculationOutcome;
use App\Domain\Assessment\CalculationRule;
use App\Domain\Assessment\ScaleBand;
use App\Domain\Assessment\ScoreInput;
use App\Models\ResultState;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\Assessment\CalculationEngineV11;

/**
 * D-3 (DEC-RESP-20261225-L): o valor canónico do motor 1.2 arredonda a seis casas, a meio para
 * cima, em vez de truncar.
 *
 * A REFERÊNCIA «ANTES» É A CÓPIA CONGELADA DA v1.1. Sem bónus nem desconto, a v1.2 era igual à
 * v1.1 byte a byte (BonusRuleTest), com a mesma truncagem; é por isso que serve aqui de motor
 * anterior, nos mesmos dados.
 *
 * O QUE ESTES TESTES FIXAM. (1) Um valor exato com até seis casas sai exato, no domínio e no
 * global; antes saía 0,000001 abaixo, e junto de um limite isso mudava a proposta e o nível.
 * (2) Nos valores típicos só a sexta casa pode mudar, e a proposta e o nível ficam iguais.
 * (3) Quando a proposta muda, muda num valor exato de limite e sobe uma unidade — a direção
 * aprovada. Nenhum deles toca no que já foi guardado: isso está em
 * `Tests\Feature\Assessment\CanonicalRoundingNoRetroactiveImpactTest`.
 */
class CanonicalSixDecimalRoundingTest extends TestCase
{
    private const LEITURA = 1;

    private const ESCRITA = 2;

    private const GRAMATICA = 3;

    private const GRID_CHANGED_PROPOSALS = 4620;

    private const GRID_CHANGED_LEVELS = 193;

    #[Test]
    public function exatamente_69_5_propoe_70_e_bom_onde_a_truncagem_propunha_69_e_suficiente(): void
    {
        // Leitura 47/60, Escrita 18/30, Gramática 16/20, pesos 30/50/20: exato 69,5.
        $scores = [
            $this->item('L', '60', '47', self::LEITURA),
            $this->item('E', '30', '18', self::ESCRITA),
            $this->item('G', '20', '16', self::GRAMATICA),
        ];
        $weights = [self::LEITURA => '30', self::ESCRITA => '50', self::GRAMATICA => '20'];

        $before = $this->before($scores, $weights);
        $after = $this->after($scores, $weights);

        $this->assertSame(['69.499999', '69', 3], [$before->normalizedValue, $before->proposedValue, $before->scaleLevelId]);
        $this->assertSame(['69.500000', '70', 4], [$after->normalizedValue, $after->proposedValue, $after->scaleLevelId]);

        // Os domínios: 78,333333… fica 78,333333 (a sétima casa é 3); os exatos não mudam.
        $this->assertSame(['78.333333', '60.000000', '80.000000'], $this->domainValues($after));
        $this->assertSame($this->domainValues($before), $this->domainValues($after));
        $this->assertSame('69.500000', $after->explanation['normalized_value']);
        $this->assertSame('70', $after->explanation['proposed_value']);
    }

    #[Test]
    public function exatamente_49_5_e_suficiente_onde_a_truncagem_dava_insuficiente(): void
    {
        // Leitura 55/60, Escrita 4/10, Gramática 1/10, pesos 30/50/20: exato 49,5, o limiar.
        $scores = [
            $this->item('L', '60', '55', self::LEITURA),
            $this->item('E', '10', '4', self::ESCRITA),
            $this->item('G', '10', '1', self::GRAMATICA),
        ];
        $weights = [self::LEITURA => '30', self::ESCRITA => '50', self::GRAMATICA => '20'];

        $before = $this->before($scores, $weights);
        $after = $this->after($scores, $weights);

        $this->assertSame(['49.499999', '49', 2], [$before->normalizedValue, $before->proposedValue, $before->scaleLevelId]);
        $this->assertSame(['49.500000', '50', 3], [$after->normalizedValue, $after->proposedValue, $after->scaleLevelId]);

        // 91,666666… arredonda para 91,666667 (antes 91,666666).
        $this->assertSame(['91.666666', '40.000000', '10.000000'], $this->domainValues($before));
        $this->assertSame(['91.666667', '40.000000', '10.000000'], $this->domainValues($after));
    }

    #[Test]
    public function com_um_dominio_dominante_o_dominio_tambem_tem_de_arredondar(): void
    {
        // Leitura 55/60 a 90 %, Escrita 4/10 a 10 %: exato 86,5. Arredondar só o global, com os
        // domínios truncados, daria 86,4999994 → 86,499999 → 86: o erro de 91,666666 (6,7e-7)
        // pesa 90 % e passa do meio da sexta casa. Por isso arredondam os dois pontos.
        $scores = [
            $this->item('L', '60', '55', self::LEITURA),
            $this->item('E', '10', '4', self::ESCRITA),
        ];
        $weights = [self::LEITURA => '90', self::ESCRITA => '10'];

        $before = $this->before($scores, $weights);
        $after = $this->after($scores, $weights);

        $this->assertSame(['86.499999', '86', 4], [$before->normalizedValue, $before->proposedValue, $before->scaleLevelId]);
        $this->assertSame(['86.500000', '87', 4], [$after->normalizedValue, $after->proposedValue, $after->scaleLevelId]);
    }

    #[Test]
    public function num_valor_tipico_so_a_sexta_casa_muda_e_a_proposta_e_o_nivel_ficam(): void
    {
        // 2/3 = 66,666666… → 66,666667 (antes 66,666666); a proposta é 67 e o nível 3 nos dois.
        $twoThirds = [$this->item('Q', '3', '2', self::LEITURA)];
        $before = $this->before($twoThirds, [self::LEITURA => '100']);
        $after = $this->after($twoThirds, [self::LEITURA => '100']);

        $this->assertSame(['66.666666', '67', 3], [$before->normalizedValue, $before->proposedValue, $before->scaleLevelId]);
        $this->assertSame(['66.666667', '67', 3], [$after->normalizedValue, $after->proposedValue, $after->scaleLevelId]);

        // A uma casa decimal também: 66,7 nos dois.
        $oneDecimal = new CalculationRule(absenceMode: 'exclude_all_warn', roundingMode: 'half_up', roundingScale: 1);
        $this->assertSame('66.7', (new CalculationEngineV11)->calculate($twoThirds, [self::LEITURA => '100'], $oneDecimal, $this->bands())->proposedValue);
        $this->assertSame('66.7', (new CalculationEngine)->calculate($twoThirds, [self::LEITURA => '100'], $oneDecimal, $this->bands())->proposedValue);

        // E um valor cuja sétima casa é menor do que 5 sai igual, byte a byte: 1/3 = 33,333333….
        $oneThird = [$this->item('Q', '3', '1', self::LEITURA)];
        $this->assertSame(
            json_encode($this->before($oneThird, [self::LEITURA => '100'])),
            json_encode($this->after($oneThird, [self::LEITURA => '100'])),
        );
    }

    #[Test]
    public function um_valor_exato_de_um_so_dominio_ja_era_exato_e_nao_muda(): void
    {
        // 99/200 = 49,5 exato: a divisão a dez casas é exata, a truncagem não lhe tocava.
        $scores = [$this->item('Q', '200', '99', self::LEITURA)];

        $this->assertSame(
            json_encode($this->before($scores, [self::LEITURA => '100'])),
            json_encode($this->after($scores, [self::LEITURA => '100'])),
        );
        $this->assertSame(['49.500000', '50', 3], [
            $this->after($scores, [self::LEITURA => '100'])->normalizedValue,
            $this->after($scores, [self::LEITURA => '100'])->proposedValue,
            $this->after($scores, [self::LEITURA => '100'])->scaleLevelId,
        ]);
    }

    /**
     * Propriedade, em composições aleatórias de um a três domínios, pesos de 1 a 100, cotações
     * inteiras e estados avaliado ou por avaliar, a zero e a uma casa:
     *  - cada domínio é o valor exato arredondado a seis casas, a meio para cima;
     *  - o global fica a menos de 0,000001 do exato, e é exatamente ele quando o exato tem até
     *    seis casas;
     *  - em relação à truncagem, cada domínio sobe 0 ou 0,000001 e o global sobe de 0 a 0,000002;
     *    nunca descem;
     *  - a proposta e o nível só mudam junto de um limite (a menos de 0,000002) e, então, sobem
     *    uma unidade — a da regra do perfil aplicada ao exato, quando ele está no limite.
     */
    #[Test]
    public function em_composicoes_aleatorias_a_proposta_so_muda_num_limite_e_sobe(): void
    {
        mt_srand(20261225);
        $domains = [self::LEITURA, self::ESCRITA, self::GRAMATICA];
        $changed = 0;
        $exactRuns = 0;

        for ($run = 0; $run < 1500; $run++) {
            $weights = [];
            foreach (array_slice($domains, 0, mt_rand(1, 3)) as $domain) {
                $weights[$domain] = (string) mt_rand(1, 100);
            }

            $scores = [];
            $sums = [];
            foreach (array_keys($weights) as $domain) {
                $sums[$domain] = ['earned' => '0', 'possible' => '0'];
                for ($index = 0, $count = mt_rand(1, 4); $index < $count; $index++) {
                    $points = (string) mt_rand(1, 20);
                    $assessed = mt_rand(0, 5) > 0;
                    $earned = $assessed ? (string) mt_rand(0, (int) $points) : null;
                    $scores[] = $this->item("D{$domain}Q{$index}", $points, $earned, $domain, $assessed ? ResultState::Assessed : ResultState::Pending);

                    if ($assessed) {
                        $sums[$domain]['earned'] = bcadd($sums[$domain]['earned'], (string) $earned, 0);
                        $sums[$domain]['possible'] = bcadd($sums[$domain]['possible'], $points, 0);
                    }
                }
            }

            foreach ([0, 1] as $scale) {
                $rule = new CalculationRule(absenceMode: 'exclude_all_warn', roundingMode: 'half_up', roundingScale: $scale);
                $before = (new CalculationEngineV11)->calculate($scores, $weights, $rule, $this->bands());
                $after = (new CalculationEngine)->calculate($scores, $weights, $rule, $this->bands());

                // Exatos, a 30 casas, a partir das somas — sem o motor.
                $weighted = '0';
                $weightSum = '0';
                foreach ($after->domains as $domain) {
                    $sum = $sums[$domain->domainId];

                    if (bccomp($sum['possible'], '0', 0) === 0) {
                        $this->assertNull($domain->normalizedValue);

                        continue;
                    }

                    $exactDomain = bcdiv(bcmul($sum['earned'], '100', 30), $sum['possible'], 30);
                    $this->assertSame($this->halfUp($exactDomain, 6), $domain->normalizedValue, "corrida {$run}, domínio {$domain->domainId}");
                    $beforeDomain = collect($before->domains)->firstWhere('domainId', $domain->domainId)?->normalizedValue;
                    $this->assertContains(bcsub((string) $domain->normalizedValue, (string) $beforeDomain, 6), ['0.000000', '0.000001'], "corrida {$run}, domínio {$domain->domainId}");
                    $weighted = bcadd($weighted, bcmul($exactDomain, $weights[$domain->domainId], 30), 30);
                    $weightSum = bcadd($weightSum, $weights[$domain->domainId], 0);
                }

                if (bccomp($weightSum, '0', 0) === 0) {
                    $this->assertNull($after->normalizedValue);
                    $this->assertSame(json_encode($before), json_encode($after));

                    continue;
                }

                $exact = bcdiv($weighted, $weightSum, 30);
                $this->assertLessThanOrEqual(0, bccomp($this->abs(bcsub((string) $after->normalizedValue, $exact, 30)), '0.000001', 30), "corrida {$run}");
                // Em relação à truncagem, o valor nunca desce e sobe no máximo 0,000002 (a truncagem
                // ficava até 0,000001 abaixo em cada domínio e outro tanto no global).
                $rise = bcsub((string) $after->normalizedValue, (string) $before->normalizedValue, 6);
                $this->assertGreaterThanOrEqual(0, bccomp($rise, '0', 6), "corrida {$run}: não desce");
                $this->assertLessThanOrEqual(0, bccomp($rise, '0.000002', 6), "corrida {$run}: sobe no máximo 0,000002");

                if (bccomp(bcadd($exact, '0', 6), $exact, 30) === 0) {
                    $exactRuns++;
                    $this->assertSame(bcadd($exact, '0', 6), $after->normalizedValue, "corrida {$run}: o exato tem até seis casas");
                }

                if ($before->proposedValue !== $after->proposedValue) {
                    $changed++;
                    // A proposta mudou: sobe uma unidade, e o exato está a menos de 0,000002 do meio
                    // entre as duas propostas. Quando o exato está no meio ou acima, a proposta nova
                    // é a regra do perfil aplicada ao exato — a que a truncagem falhava.
                    $unit = $scale === 0 ? '1' : '0.'.str_repeat('0', $scale - 1).'1';
                    $this->assertSame(bcadd((string) $before->proposedValue, $unit, $scale), $after->proposedValue, "corrida {$run}: sobe uma unidade");
                    $halfPoint = bcsub((string) $after->proposedValue, '0.'.str_repeat('0', $scale).'5', 30);
                    $this->assertLessThan(0, bccomp($this->abs(bcsub($exact, $halfPoint, 30)), '0.000002', 30), "corrida {$run}: junto de um limite");

                    if (bccomp($exact, $halfPoint, 30) >= 0) {
                        $this->assertSame($this->halfUp($exact, $scale), $after->proposedValue, "corrida {$run}: a proposta nova é a do valor exato");
                    }
                }

                if ($before->scaleLevelId !== $after->scaleLevelId) {
                    $changed++;
                    // O nível mudou: sobe um, e o exato está a menos de 0,000002 do mínimo da banda nova.
                    $this->assertSame((int) $before->scaleLevelId + 1, $after->scaleLevelId, "corrida {$run}: sobe um nível");
                    $bandMin = collect($this->bands())->firstWhere('id', $after->scaleLevelId)?->bandMin;
                    $this->assertLessThan(0, bccomp($this->abs(bcsub($exact, (string) $bandMin, 30)), '0.000002', 30), "corrida {$run}: junto do mínimo da banda");
                }
            }
        }

        // O gerador produz valores exatos. Mudanças de proposta, nestas composições, não houve
        // nenhuma: chegar exatamente a um limite com vários domínios é raro (a grelha abaixo
        // procura-as de propósito).
        $this->assertGreaterThan(0, $exactRuns);
        $this->assertSame(0, $changed);
    }

    /**
     * A grelha inteira do exemplo da análise: Leitura x/60, Escrita y/30, Gramática z/20, pesos
     * 30/50/20, a zero casas, todas as 39 711 combinações. As que mudam são exatamente as que têm
     * o valor exato num limite com sete ou mais casas perdidas pela truncagem — e sobem.
     */
    #[Test]
    public function na_grelha_do_exemplo_so_mudam_os_valores_exatos_de_limite(): void
    {
        $weights = [self::LEITURA => '30', self::ESCRITA => '50', self::GRAMATICA => '20'];
        $changedProposals = 0;
        $changedLevels = 0;
        $total = 0;

        for ($x = 0; $x <= 60; $x++) {
            for ($y = 0; $y <= 30; $y++) {
                for ($z = 0; $z <= 20; $z++) {
                    $total++;
                    $scores = [
                        $this->item('L', '60', (string) $x, self::LEITURA),
                        $this->item('E', '30', (string) $y, self::ESCRITA),
                        $this->item('G', '20', (string) $z, self::GRAMATICA),
                    ];
                    $before = $this->before($scores, $weights);
                    $after = $this->after($scores, $weights);

                    // O exato: (30·x/60 + 50·y/30 + 20·z/20) = x/2 + 5y/3 + z.
                    $exact = bcadd(bcadd(bcdiv((string) $x, '2', 30), bcdiv((string) (5 * $y), '3', 30), 30), (string) $z, 30);
                    $isBoundary = bccomp(bcadd($exact, '0', 1), $exact, 30) === 0 && str_ends_with(bcadd($exact, '0', 1), '.5');
                    $exactHalfLevel = in_array(bcadd($exact, '0', 6), ['19.500000', '49.500000', '69.500000', '89.500000'], true)
                        && bccomp(bcadd($exact, '0', 6), $exact, 30) === 0;

                    if ($before->proposedValue !== $after->proposedValue) {
                        $changedProposals++;
                        $this->assertTrue($isBoundary, "{$x}/{$y}/{$z}: só um X,5 exato muda a proposta");
                        $this->assertSame($this->halfUp($exact, 0), $after->proposedValue, "{$x}/{$y}/{$z}");
                        $this->assertSame(bcadd((string) $before->proposedValue, '1', 0), $after->proposedValue, "{$x}/{$y}/{$z}: sobe");
                    } elseif ($isBoundary) {
                        // Um X,5 exato que a truncagem já não falhava (a divisão era exata).
                        $this->assertSame($this->halfUp($exact, 0), $after->proposedValue, "{$x}/{$y}/{$z}");
                    }

                    if ($before->scaleLevelId !== $after->scaleLevelId) {
                        $changedLevels++;
                        $this->assertTrue($exactHalfLevel, "{$x}/{$y}/{$z}: só um limite de nível exato muda o nível");
                        $this->assertSame((int) $before->scaleLevelId + 1, $after->scaleLevelId, "{$x}/{$y}/{$z}: sobe");
                    }

                    // Fora dos limites, a proposta e o nível ficam; o valor sobe 0 a 0,000002.
                    $rise = bcsub((string) $after->normalizedValue, (string) $before->normalizedValue, 6);
                    $this->assertGreaterThanOrEqual(0, bccomp($rise, '0', 6), "{$x}/{$y}/{$z}");
                    $this->assertLessThanOrEqual(0, bccomp($rise, '0.000002', 6), "{$x}/{$y}/{$z}");
                }
            }
        }

        $this->assertSame(39711, $total);
        // Fixados, e contados à parte com Decimal em Python: um X,5 exato pede x ímpar e y
        // múltiplo de 3; a truncagem falhava-o quando a Leitura (5x/3 %) é uma dízima infinita,
        // x não múltiplo de 3 — 20 valores de x × 11 de y × 21 de z = 4620. Os níveis: as 193
        // dessas em que o exato é 19,5, 49,5, 69,5 ou 89,5.
        $this->assertSame(self::GRID_CHANGED_PROPOSALS, $changedProposals);
        $this->assertSame(self::GRID_CHANGED_LEVELS, $changedLevels);
    }

    /**
     * @param  list<ScoreInput>  $scores
     * @param  array<int, string>  $weights
     */
    private function before(array $scores, array $weights): CalculationOutcome
    {
        return (new CalculationEngineV11)->calculate($scores, $weights, $this->rule(), $this->bands());
    }

    /**
     * @param  list<ScoreInput>  $scores
     * @param  array<int, string>  $weights
     */
    private function after(array $scores, array $weights): CalculationOutcome
    {
        return (new CalculationEngine)->calculate($scores, $weights, $this->rule(), $this->bands());
    }

    /**
     * @return list<string|null>
     */
    private function domainValues(CalculationOutcome $outcome): array
    {
        return array_map(fn ($domain) => $domain->normalizedValue, $outcome->domains);
    }

    private function rule(): CalculationRule
    {
        return new CalculationRule(absenceMode: 'exclude_all_warn', roundingMode: 'half_up', roundingScale: 0);
    }

    /**
     * As bandas da «Escala 1 a 5» do sistema (SystemScalesSeeder).
     *
     * @return list<ScaleBand>
     */
    private function bands(): array
    {
        return [
            new ScaleBand(1, '0.000000', '19.499999'),
            new ScaleBand(2, '19.500000', '49.499999'),
            new ScaleBand(3, '49.500000', '69.499999'),
            new ScaleBand(4, '69.500000', '89.499999'),
            new ScaleBand(5, '89.500000', '100.000000'),
        ];
    }

    private function item(string $code, string $possible, ?string $earned, int $domain, ResultState $state = ResultState::Assessed): ScoreInput
    {
        return new ScoreInput(
            instrumentId: 1,
            itemCode: $code,
            pointsPossible: $possible,
            state: $state,
            pointsEarned: $earned,
            isBonus: false,
            eligible: true,
            allocations: [['domain_id' => $domain, 'allocation_percent' => '100']],
        );
    }

    /** Meio para cima, positivo, a 30 casas — a referência, escrita à parte do motor. */
    private function halfUp(string $value, int $decimals): string
    {
        return bcadd(bcadd($value, '0.'.str_repeat('0', $decimals).'5', 30), '0', $decimals);
    }

    private function abs(string $value): string
    {
        return ltrim($value, '-');
    }
}
