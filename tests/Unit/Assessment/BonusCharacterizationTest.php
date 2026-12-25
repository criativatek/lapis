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
 * Os seis casos caracterizados antes da regra (frente lapis-31, 23/12/2026), agora a
 * afirmar a regra do motor v1.2 (adenda definitiva; DEC-RESP-20261224-C e -D).
 *
 * Até à v1.1 o bónus passava dos 100 %, transitava para outros elementos do mesmo domínio
 * e contava com as questões obrigatórias por decidir, e um desconto levava o domínio abaixo
 * de 0. Cada teste diz o valor de então e o de agora. A regra completa está no
 * BonusRuleTest.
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
    public function um_bonus_ja_nao_leva_o_dominio_acima_de_100_por_cento(): void
    {
        // Elemento de 20 (2 × 10) + bónus de 2 atribuído. v1.1: 22/20 = 110 %. Agora a margem é 0.
        $domains = $this->domains([
            $this->item(1, 'Q1', '10', '10', self::ESCRITA),
            $this->item(1, 'Q2', '10', '10', self::ESCRITA),
            $this->item(1, 'B', '2', '2', self::ESCRITA, bonus: true),
        ], [self::ESCRITA => '100']);

        $this->assertSame('100.000000', $domains[self::ESCRITA]);
    }

    #[Test]
    public function o_excedente_ja_nao_transita_para_outro_elemento_do_mesmo_dominio(): void
    {
        // Exemplo do responsável: Teste 1 = 110 % brutos, Teste 2 = 70 %, igual ponderação.
        // v1.1: (22 + 14) / 40 = 90 %. Agora: (20 + 14) / 40 = 85 %.
        $domains = $this->domains([
            $this->item(1, 'Q1', '10', '10', self::ESCRITA),
            $this->item(1, 'Q2', '10', '10', self::ESCRITA),
            $this->item(1, 'B', '2', '2', self::ESCRITA, bonus: true),
            $this->item(2, 'Q1', '10', '7', self::ESCRITA),
            $this->item(2, 'Q2', '10', '7', self::ESCRITA),
        ], [self::ESCRITA => '100']);

        $this->assertSame('85.000000', $domains[self::ESCRITA]);
    }

    #[Test]
    public function o_bonus_espera_pela_obrigatoria_por_decidir_r9(): void
    {
        // Q2 por corrigir sai do denominador. v1.1: o bónus somava, (8 + 1) / 10 = 90 %.
        // Agora o bónus fica pendente até a Q2 ser decidida: 8 / 10 = 80 %, provisório.
        $domains = $this->domains([
            $this->item(1, 'Q1', '10', '8', self::ESCRITA),
            $this->item(1, 'Q2', '10', null, self::ESCRITA),
            $this->item(1, 'B', '2', '1', self::ESCRITA, bonus: true),
        ], [self::ESCRITA => '100']);

        $this->assertSame('80.000000', $domains[self::ESCRITA]);
    }

    #[Test]
    public function num_elemento_com_dois_dominios_a_escrita_fica_nos_100_e_a_leitura_nao_recebe_nada(): void
    {
        // Leitura 6/10, Escrita 10/10 + bónus 2 na Escrita: o elemento fica a 18/20 = 90 %,
        // e na v1.1 a Escrita ficava a 120 %. Agora fica a 100 %, e o bónus nunca chega à Leitura.
        $domains = $this->domains([
            $this->item(1, 'L', '10', '6', self::LEITURA),
            $this->item(1, 'E', '10', '10', self::ESCRITA),
            $this->item(1, 'B', '2', '2', self::ESCRITA, bonus: true),
        ], [self::LEITURA => '50', self::ESCRITA => '50']);

        $this->assertSame('60.000000', $domains[self::LEITURA]);
        $this->assertSame('100.000000', $domains[self::ESCRITA]);
    }

    #[Test]
    public function um_bonus_sem_dominio_continua_sem_efeito_em_nenhum_dominio(): void
    {
        $scores = [
            $this->item(1, 'Q1', '10', '8', self::ESCRITA),
            new ScoreInput(instrumentId: 1, itemCode: 'B', pointsPossible: '2', state: ResultState::Assessed, pointsEarned: '2', isBonus: true, eligible: true, allocations: []),
        ];

        $this->assertSame('80.000000', $this->domains($scores, [self::ESCRITA => '100'])[self::ESCRITA]);
    }

    #[Test]
    public function um_desconto_ja_nao_leva_o_dominio_abaixo_de_zero(): void
    {
        // Item de «desconto» (bónus de cotação 0) com −5 e as questões a 0. v1.1: −25 %.
        // Agora: «Uma penalização nunca pode originar uma classificação inferior a zero.» (DEC-D, B1).
        $domains = $this->domains([
            $this->item(1, 'Q1', '10', '0', self::ESCRITA),
            $this->item(1, 'Q2', '10', '0', self::ESCRITA),
            $this->item(1, 'PEN', '0', '-5', self::ESCRITA, bonus: true),
        ], [self::ESCRITA => '100']);

        $this->assertSame('0.000000', $domains[self::ESCRITA]);
    }
}
