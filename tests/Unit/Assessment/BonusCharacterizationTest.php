<?php

namespace Tests\Unit\Assessment;

use App\Domain\Assessment\CalculationEngine;
use App\Domain\Assessment\CalculationRule;
use App\Domain\Assessment\ScaleBand;
use App\Domain\Assessment\ScoreInput;
use App\Models\ResultState;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * CARACTERIZAÇÃO do tratamento atual dos itens de bónus (frente lapis-31, 23/12/2026).
 *
 * Fixa o comportamento de HOJE, antes da regra aprovada pelo responsável (DR-2 e R9):
 * o bónus passa dos 100 %, transita para outros elementos do mesmo domínio e conta com
 * as questões obrigatórias por decidir. Estes testes falham de propósito quando a regra
 * nova entrar no CalculationEngine — e passam então a afirmar a regra nova, na mesma PR.
 *
 * Dados: o motor é puro, por isso sem base de dados. Domínios: 1 = Escrita, 2 = Leitura.
 */
class BonusCharacterizationTest extends TestCase
{
    private const ESCRITA = 1;

    private const LEITURA = 2;

    private CalculationEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->engine = new CalculationEngine;
    }

    private function item(int $instrument, string $code, string $possible, ?string $earned, int $domain, bool $bonus = false, ResultState $state = ResultState::Assessed): ScoreInput
    {
        return new ScoreInput(
            instrumentId: $instrument,
            itemCode: $code,
            pointsPossible: $possible,
            state: $earned === null && $state === ResultState::Assessed ? ResultState::Pending : $state,
            pointsEarned: $earned,
            isBonus: $bonus,
            eligible: true,
            allocations: [['domain_id' => $domain, 'allocation_percent' => '100']],
        );
    }

    private function rule(): CalculationRule
    {
        return new CalculationRule(absenceMode: 'exclude_all_warn', roundingMode: 'half_up', roundingScale: 0);
    }

    /**
     * @param  list<ScoreInput>  $scores
     * @param  array<int, string>  $weights
     * @return array<int, string|null> domain id => normalized value
     */
    private function domains(array $scores, array $weights): array
    {
        $outcome = $this->engine->calculate($scores, $weights, $this->rule(), [
            new ScaleBand(5, '89.500000', '100.000000'),
        ]);
        $out = [];
        foreach ($outcome->explanation['domains'] as $domain) {
            $out[$domain['domain_id']] = $domain['normalized_value'];
        }

        return $out;
    }

    #[Test]
    public function hoje_um_bonus_leva_o_dominio_acima_de_100_por_cento(): void
    {
        // Elemento de 20 (2 × 10) + bónus de 2 atribuído: 22/20.
        $domains = $this->domains([
            $this->item(1, 'Q1', '10', '10', self::ESCRITA),
            $this->item(1, 'Q2', '10', '10', self::ESCRITA),
            $this->item(1, 'B', '2', '2', self::ESCRITA, bonus: true),
        ], [self::ESCRITA => '100']);

        $this->assertSame('110.000000', $domains[self::ESCRITA]);
    }

    #[Test]
    public function hoje_o_excedente_transita_para_outro_elemento_do_mesmo_dominio(): void
    {
        // Exemplo do responsável: Teste 1 = 110 % brutos, Teste 2 = 70 %, igual ponderação.
        // Hoje: (22 + 14) / 40 = 90 %. Regra aprovada: (20 + 14) / 40 = 85 %.
        $domains = $this->domains([
            $this->item(1, 'Q1', '10', '10', self::ESCRITA),
            $this->item(1, 'Q2', '10', '10', self::ESCRITA),
            $this->item(1, 'B', '2', '2', self::ESCRITA, bonus: true),
            $this->item(2, 'Q1', '10', '7', self::ESCRITA),
            $this->item(2, 'Q2', '10', '7', self::ESCRITA),
        ], [self::ESCRITA => '100']);

        $this->assertSame('90.000000', $domains[self::ESCRITA]);
    }

    #[Test]
    public function hoje_o_bonus_conta_com_a_obrigatoria_por_decidir_r9(): void
    {
        // Q2 por corrigir sai do denominador; o bónus soma: (8 + 1) / 10 = 90 % em vez de 80 %.
        $domains = $this->domains([
            $this->item(1, 'Q1', '10', '8', self::ESCRITA),
            $this->item(1, 'Q2', '10', null, self::ESCRITA),
            $this->item(1, 'B', '2', '1', self::ESCRITA, bonus: true),
        ], [self::ESCRITA => '100']);

        $this->assertSame('90.000000', $domains[self::ESCRITA]);
    }

    #[Test]
    public function hoje_num_elemento_com_dois_dominios_a_escrita_passa_de_100_com_o_elemento_abaixo(): void
    {
        // Leitura 6/10, Escrita 10/10 + bónus 2 na Escrita: o elemento fica a 18/20 = 90 %,
        // mas a Escrita fica a 120 % — e é o domínio que entra na proposta.
        $domains = $this->domains([
            $this->item(1, 'L', '10', '6', self::LEITURA),
            $this->item(1, 'E', '10', '10', self::ESCRITA),
            $this->item(1, 'B', '2', '2', self::ESCRITA, bonus: true),
        ], [self::LEITURA => '50', self::ESCRITA => '50']);

        $this->assertSame('60.000000', $domains[self::LEITURA]);
        $this->assertSame('120.000000', $domains[self::ESCRITA]);
    }

    #[Test]
    public function hoje_um_bonus_sem_dominio_nao_tem_efeito_em_nenhum_dominio(): void
    {
        $scores = [
            $this->item(1, 'Q1', '10', '8', self::ESCRITA),
            new ScoreInput(instrumentId: 1, itemCode: 'B', pointsPossible: '2', state: ResultState::Assessed, pointsEarned: '2', isBonus: true, eligible: true, allocations: []),
        ];

        $this->assertSame('80.000000', $this->domains($scores, [self::ESCRITA => '100'])[self::ESCRITA]);
    }

    #[Test]
    public function hoje_um_desconto_negativo_pode_levar_o_dominio_abaixo_de_zero(): void
    {
        // Item de «desconto» (bónus de cotação 0) com −5 e as questões a 0: −25 %.
        // Fora do âmbito desta frente (penalizações): fica caracterizado, não corrigido.
        $domains = $this->domains([
            $this->item(1, 'Q1', '10', '0', self::ESCRITA),
            $this->item(1, 'Q2', '10', '0', self::ESCRITA),
            $this->item(1, 'PEN', '0', '-5', self::ESCRITA, bonus: true),
        ], [self::ESCRITA => '100']);

        $this->assertSame('-25.000000', $domains[self::ESCRITA]);
    }
}
