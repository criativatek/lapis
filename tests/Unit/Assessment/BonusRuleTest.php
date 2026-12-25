<?php

namespace Tests\Unit\Assessment;

use App\Domain\Assessment\CalculationEngine;
use App\Domain\Assessment\CalculationOutcome;
use App\Domain\Assessment\CalculationRule;
use App\Domain\Assessment\ScaleBand;
use App\Domain\Assessment\ScoreInput;
use App\Models\ResultState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\Assessment\CalculationEngineV11;

/**
 * A regra do bónus do motor v1.2: limitado por aluno × elemento × domínio.
 *
 * Fontes: a adenda definitiva do bónus (23/12), o desenho técnico
 * (lapis-preservation/bonus-limite-dominio-20261223/01-desenho-tecnico.md, exemplos A–L),
 * DEC-RESP-20261224-C (BONUS-1 a 3) e DEC-RESP-20261224-D (B1 a B4).
 *
 * O motor é puro, por isso não há base de dados. Domínios: 1 = Escrita, 2 = Leitura.
 */
class BonusRuleTest extends TestCase
{
    private const ESCRITA = 1;

    private const LEITURA = 2;

    private CalculationEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->engine = new CalculationEngine;
    }

    /**
     * @param  list<array{domain_id: int, allocation_percent: string}>|null  $allocations
     */
    private function item(
        string $code,
        string $possible,
        ?string $earned,
        int $domain = self::ESCRITA,
        bool $bonus = false,
        ResultState $state = ResultState::Assessed,
        int $instrument = 1,
        ?array $allocations = null,
    ): ScoreInput {
        return new ScoreInput(
            instrumentId: $instrument,
            itemCode: $code,
            pointsPossible: $possible,
            state: $state,
            pointsEarned: $state === ResultState::Assessed ? $earned : null,
            isBonus: $bonus,
            eligible: true,
            allocations: $allocations ?? [['domain_id' => $domain, 'allocation_percent' => '100']],
        );
    }

    private function bonus(string $code, string $earned, int $domain = self::ESCRITA, int $instrument = 1, string $possible = '5'): ScoreInput
    {
        return $this->item($code, $possible, $earned, $domain, bonus: true, instrument: $instrument);
    }

    private function deduction(string $code, string $earned, int $domain = self::ESCRITA, int $instrument = 1): ScoreInput
    {
        return $this->item($code, '0', $earned, $domain, bonus: true, instrument: $instrument);
    }

    /**
     * @param  list<ScoreInput>  $scores
     * @param  array<int, string>  $weights
     * @param  list<ScaleBand>  $bands
     */
    private function calculate(array $scores, array $weights = [self::ESCRITA => '100'], string $absence = 'exclude_all_warn', array $bands = []): CalculationOutcome
    {
        return $this->engine->calculate($scores, $weights, new CalculationRule(absenceMode: $absence, roundingMode: 'half_up', roundingScale: 0), $bands);
    }

    private function domainValue(CalculationOutcome $outcome, int $domain): ?string
    {
        return $this->domainExplanation($outcome, $domain)['normalized_value'];
    }

    /**
     * @return array<string, mixed>
     */
    private function domainExplanation(CalculationOutcome $outcome, int $domain): array
    {
        foreach ($outcome->explanation['domains'] as $explanation) {
            if ($explanation['domain_id'] === $domain) {
                return $explanation;
            }
        }

        $this->fail("Domínio {$domain} sem explicação.");
    }

    /**
     * @return array<string, mixed>
     */
    private function bonusOf(CalculationOutcome $outcome, int $domain, int $instrument = 1): array
    {
        foreach ($this->domainExplanation($outcome, $domain)['bonus'] ?? [] as $entry) {
            if ($entry['instrument_id'] === $instrument) {
                return $entry;
            }
        }

        $this->fail("Sem explicação do bónus no domínio {$domain}, elemento {$instrument}.");
    }

    #[Test]
    public function a_versao_do_motor_e_a_1_2(): void
    {
        $this->assertSame('1.2', CalculationEngine::VERSION);
    }

    #[Test]
    public function exemplo_a_do_responsavel_escrita_30_normal_29_bonus_3_aplica_1(): void
    {
        $outcome = $this->calculate([
            $this->item('Q1', '30', '29'),
            $this->bonus('B', '3'),
        ]);

        $this->assertSame('100.000000', $this->domainValue($outcome, self::ESCRITA));
        $this->assertSame('30.0000', $outcome->domains[0]->pointsEarned);
        $this->assertSame('30.0000', $outcome->domains[0]->pointsPossible);
        $bonus = $this->bonusOf($outcome, self::ESCRITA);
        $this->assertSame('3.0000', $bonus['awarded']);
        $this->assertSame('1.0000', $bonus['applied']);
        $this->assertSame('applied', $bonus['status']);
    }

    #[Test]
    public function a_pontuacao_lancada_fica_registada_tal_como_esta(): void
    {
        $outcome = $this->calculate([
            $this->item('Q1', '30', '29'),
            $this->bonus('B', '3'),
        ]);

        $earned = array_column($this->domainExplanation($outcome, self::ESCRITA)['included'], 'earned', 'item');
        $this->assertSame(['Q1' => '29', 'B' => '3'], $earned);
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function bonus1(): iterable
    {
        // DEC-C, BONUS-1, domínio de 20: pontuação / bónus / penalização → resultado.
        yield '20/2/2 → 18' => ['20', '2', '-2', '90.000000'];
        yield '19/2/2 → 18' => ['19', '2', '-2', '90.000000'];
        yield '18/2/2 → 18' => ['18', '2', '-2', '90.000000'];
        yield '16/3/2 → 17' => ['16', '3', '-2', '85.000000'];
        yield '20/2/0 → 20' => ['20', '2', '0', '100.000000'];
    }

    #[Test]
    #[DataProvider('bonus1')]
    public function bonus_1_a_margem_conta_se_antes_da_penalizacao(string $earned, string $bonus, string $penalty, string $expected): void
    {
        $scores = [$this->item('Q1', '20', $earned), $this->bonus('B', $bonus)];

        if ($penalty !== '0') {
            $scores[] = $this->deduction('PEN', $penalty);
        }

        $this->assertSame($expected, $this->domainValue($this->calculate($scores), self::ESCRITA));
    }

    #[Test]
    public function exemplo_b_o_excedente_nao_transita_para_outro_elemento(): void
    {
        $outcome = $this->calculate([
            $this->item('Q1', '20', '20', instrument: 1),
            $this->bonus('B', '2', instrument: 1),
            $this->item('Q1', '20', '14', instrument: 2),
        ]);

        $this->assertSame('85.000000', $this->domainValue($outcome, self::ESCRITA));
        $this->assertSame('0.0000', $this->bonusOf($outcome, self::ESCRITA, 1)['applied']);
    }

    #[Test]
    public function exemplos_c_e_d_o_bonus_nunca_chega_a_outro_dominio(): void
    {
        // C: E 10/10 + 2, L 6/10 — elemento a 18/20, mas a Leitura não recebe nada.
        $c = $this->calculate([
            $this->item('L', '10', '6', self::LEITURA),
            $this->item('E', '10', '10', self::ESCRITA),
            $this->bonus('B', '2', self::ESCRITA),
        ], [self::LEITURA => '50', self::ESCRITA => '50']);

        $this->assertSame('60.000000', $this->domainValue($c, self::LEITURA));
        $this->assertSame('100.000000', $this->domainValue($c, self::ESCRITA));
        $this->assertArrayNotHasKey('bonus', $this->domainExplanation($c, self::LEITURA));

        // D: E 8/10 + 3 → aplicado 2.
        $d = $this->calculate([
            $this->item('L', '10', '6', self::LEITURA),
            $this->item('E', '10', '8', self::ESCRITA),
            $this->bonus('B', '3', self::ESCRITA),
        ], [self::LEITURA => '50', self::ESCRITA => '50']);

        $this->assertSame('60.000000', $this->domainValue($d, self::LEITURA));
        $this->assertSame('100.000000', $this->domainValue($d, self::ESCRITA));
        $this->assertSame('2.0000', $this->bonusOf($d, self::ESCRITA)['applied']);
    }

    #[Test]
    public function exemplo_e_o_bonus_espera_pela_obrigatoria_por_corrigir_ou_em_revisao(): void
    {
        foreach ([ResultState::Pending, ResultState::UnderReview] as $state) {
            $outcome = $this->calculate([
                $this->item('Q1', '10', '8'),
                $this->item('Q2', '10', null, state: $state),
                $this->bonus('B', '1'),
            ]);

            $this->assertSame('80.000000', $this->domainValue($outcome, self::ESCRITA), $state->value);
            $this->assertSame('pending_mandatory', $this->bonusOf($outcome, self::ESCRITA)['status']);
            $this->assertSame('0.0000', $this->bonusOf($outcome, self::ESCRITA)['applied']);
        }
    }

    #[Test]
    public function exemplo_f_os_pendentes_de_outro_dominio_nao_impedem_o_bonus(): void
    {
        $outcome = $this->calculate([
            $this->item('E1', '10', '8', self::ESCRITA),
            $this->item('L1', '10', null, self::LEITURA, state: ResultState::Pending),
            $this->bonus('B', '1', self::ESCRITA),
        ], [self::LEITURA => '50', self::ESCRITA => '50']);

        $this->assertSame('90.000000', $this->domainValue($outcome, self::ESCRITA));
        $this->assertSame('applied', $this->bonusOf($outcome, self::ESCRITA)['status']);
    }

    #[Test]
    public function exemplo_g_e_bonus_2_varios_bonus_somam_se_antes_do_limite_e_mostram_se_em_conjunto(): void
    {
        $outcome = $this->calculate([
            $this->item('Q1', '20', '18'),
            $this->bonus('Q7', '2'),
            $this->bonus('Q9', '2'),
        ]);

        $this->assertSame('100.000000', $this->domainValue($outcome, self::ESCRITA));
        $bonus = $this->bonusOf($outcome, self::ESCRITA);
        $this->assertSame('4.0000', $bonus['awarded']);
        $this->assertSame('2.0000', $bonus['applied']);
        // «Bónus atribuído: 4 · Aplicado: 2» com «Q7: +2 · Q9: +2»: o aplicado não se reparte por item.
        $this->assertSame([['item' => 'Q7', 'awarded' => '2.0000'], ['item' => 'Q9', 'awarded' => '2.0000']], $bonus['items']);
    }

    #[Test]
    public function exemplo_h_na_e_dispensada_ficam_fora_da_margem(): void
    {
        foreach ([ResultState::NotApplicable, ResultState::Exempt] as $state) {
            $outcome = $this->calculate([
                $this->item('Q1', '10', '8'),
                $this->item('Q2', '10', null, state: $state),
                $this->bonus('B', '3'),
            ]);

            $this->assertSame('100.000000', $this->domainValue($outcome, self::ESCRITA), $state->value);
            $this->assertSame('2.0000', $this->bonusOf($outcome, self::ESCRITA)['applied']);
        }
    }

    #[Test]
    public function exemplo_i_a_falta_a_zero_entra_na_margem(): void
    {
        $outcome = $this->calculate([
            $this->item('Q1', '10', '8'),
            $this->item('Q2', '10', null, state: ResultState::Absent),
            $this->bonus('B', '3'),
        ], absence: 'zero_all');

        $this->assertSame('55.000000', $this->domainValue($outcome, self::ESCRITA));
        $this->assertSame('3.0000', $this->bonusOf($outcome, self::ESCRITA)['applied']);
    }

    #[Test]
    public function exemplo_j_sem_cotacao_normal_nao_ha_percentagem_artificial_e_fica_sinalizado(): void
    {
        // Elemento 2 só com bónus na Escrita: não entra no domínio, nem através do elemento 1.
        $outcome = $this->calculate([
            $this->item('Q1', '10', '6', instrument: 1),
            $this->bonus('B', '3', instrument: 2),
        ]);

        $this->assertSame('60.000000', $this->domainValue($outcome, self::ESCRITA));
        $this->assertSame('no_normal_points', $this->bonusOf($outcome, self::ESCRITA, 2)['status']);

        $alone = $this->calculate([$this->bonus('B', '3')]);
        $this->assertNull($this->domainValue($alone, self::ESCRITA));
        $this->assertNull($alone->normalizedValue);
    }

    #[Test]
    public function exemplo_k_a_questao_repartida_conta_por_fracao_sem_redistribuicao(): void
    {
        $split = [['domain_id' => self::LEITURA, 'allocation_percent' => '50'], ['domain_id' => self::ESCRITA, 'allocation_percent' => '50']];
        $outcome = $this->calculate([
            $this->item('L', '10', '10', self::LEITURA),
            $this->item('E', '10', '6', self::ESCRITA),
            $this->item('B', '2', '2', bonus: true, allocations: $split),
        ], [self::LEITURA => '50', self::ESCRITA => '50']);

        $this->assertSame('100.000000', $this->domainValue($outcome, self::LEITURA));
        $this->assertSame('70.000000', $this->domainValue($outcome, self::ESCRITA));
        $this->assertSame('0.0000', $this->bonusOf($outcome, self::LEITURA)['applied']);
        $this->assertSame('1.0000', $this->bonusOf($outcome, self::ESCRITA)['applied']);
    }

    #[Test]
    public function exemplo_l_o_limite_atua_antes_da_ponderacao(): void
    {
        $outcome = $this->calculate([
            $this->item('L', '10', '5', self::LEITURA),
            $this->item('E', '10', '9', self::ESCRITA),
            $this->bonus('B', '3', self::ESCRITA),
        ], [self::LEITURA => '30', self::ESCRITA => '70']);

        // 0,3 × 50 + 0,7 × 100 = 85 (na v1.1: 0,3 × 50 + 0,7 × 120 = 99).
        $this->assertSame('85.000000', $outcome->normalizedValue);
    }

    #[Test]
    public function b1_piso_de_zero_por_aluno_elemento_e_dominio(): void
    {
        // DEC-D, B1: «Uma penalização nunca pode originar uma classificação inferior a zero.»
        // Leitura em vigor (por confirmar): o piso aplica-se a cada elemento × domínio.
        // T1: 1/20 com −3 conta 0 (e não −2); T2: 10/20. Domínio: (0 + 10) / 40 = 25 %.
        // Com um piso só no agregado daria (−2 + 10) / 40 = 20 %: é este teste que muda.
        $outcome = $this->calculate([
            $this->item('Q1', '20', '1', instrument: 1),
            $this->deduction('PEN', '-3', instrument: 1),
            $this->item('Q1', '20', '10', instrument: 2),
        ]);

        $this->assertSame('25.000000', $this->domainValue($outcome, self::ESCRITA));
        $this->assertTrue($this->bonusOf($outcome, self::ESCRITA, 1)['floored_at_zero']);
        $this->assertSame('-3.0000', $this->bonusOf($outcome, self::ESCRITA, 1)['deductions']);
    }

    #[Test]
    public function b1_um_desconto_que_nao_passa_de_zero_aplica_se_por_inteiro(): void
    {
        $outcome = $this->calculate([
            $this->item('Q1', '20', '5'),
            $this->deduction('PEN', '-3'),
        ]);

        $this->assertSame('10.000000', $this->domainValue($outcome, self::ESCRITA));
        $this->assertFalse($this->bonusOf($outcome, self::ESCRITA)['floored_at_zero']);
        $this->assertSame('none', $this->bonusOf($outcome, self::ESCRITA)['status']);
    }

    #[Test]
    public function b2_com_falta_a_zero_quem_faltou_a_todas_as_normais_nao_beneficia_do_bonus(): void
    {
        $outcome = $this->calculate([
            $this->item('Q1', '10', null, state: ResultState::Absent),
            $this->item('Q2', '10', null, state: ResultState::AbsentJustified),
            $this->bonus('B', '3'),
        ], absence: 'zero_all');

        // O domínio mantém o que a falta dá hoje (0 %); o bónus não o transforma.
        $this->assertSame('0.000000', $this->domainValue($outcome, self::ESCRITA));
        $this->assertSame('absent', $this->bonusOf($outcome, self::ESCRITA)['status']);
        $this->assertSame('0.0000', $this->bonusOf($outcome, self::ESCRITA)['applied']);
    }

    #[Test]
    public function b2_com_falta_excluida_quem_faltou_a_todas_as_normais_fica_sem_valor(): void
    {
        $outcome = $this->calculate([
            $this->item('Q1', '10', null, state: ResultState::Absent),
            $this->item('Q2', '10', null, state: ResultState::Absent),
            $this->bonus('B', '3'),
        ], absence: 'exclude_all_warn');

        $this->assertNull($this->domainValue($outcome, self::ESCRITA));
        $this->assertSame('absent', $this->bonusOf($outcome, self::ESCRITA)['status']);
        $excluded = array_column($this->domainExplanation($outcome, self::ESCRITA)['excluded'], 'reason');
        $this->assertSame(['absent', 'absent'], $excluded);
    }

    #[Test]
    public function b2_uma_falta_so_numa_parte_das_normais_nao_tira_o_bonus(): void
    {
        $outcome = $this->calculate([
            $this->item('Q1', '10', null, state: ResultState::Absent),
            $this->item('Q2', '10', '5'),
            $this->bonus('B', '3'),
        ], absence: 'zero_all');

        $this->assertSame('40.000000', $this->domainValue($outcome, self::ESCRITA));
        $this->assertSame('applied', $this->bonusOf($outcome, self::ESCRITA)['status']);
    }

    #[Test]
    public function b3_a_precisao_interna_mantem_se_sem_arredondamento_novo(): void
    {
        // Bónus de 1 numa questão repartida em três: 0,3333… por domínio, guardado com 4 casas.
        $thirds = [['domain_id' => self::ESCRITA, 'allocation_percent' => '33.33'], ['domain_id' => self::LEITURA, 'allocation_percent' => '66.67']];
        $outcome = $this->calculate([
            $this->item('E', '10', '5', self::ESCRITA),
            $this->item('L', '10', '5', self::LEITURA),
            $this->item('B', '1', '1', bonus: true, allocations: $thirds),
        ], [self::ESCRITA => '50', self::LEITURA => '50']);

        $this->assertSame('0.3333', $this->bonusOf($outcome, self::ESCRITA)['applied']);
        $this->assertSame('53.333000', $this->domainValue($outcome, self::ESCRITA));
        $this->assertSame('56.667000', $this->domainValue($outcome, self::LEITURA));
    }

    #[Test]
    public function b4_o_desconto_aplica_se_com_o_bonus_pendente_e_o_resultado_fica_parcial(): void
    {
        $outcome = $this->calculate([
            $this->item('Q1', '10', '8'),
            $this->item('Q2', '10', null, state: ResultState::Pending),
            $this->bonus('B', '2'),
            $this->deduction('PEN', '-2'),
        ]);

        // (8 + 0 − 2) / 10 = 60 %, provisório: a explicação tem o item por corrigir, que é
        // o que o sinal existente (Observation::partial / is_partial) lê.
        $this->assertSame('60.000000', $this->domainValue($outcome, self::ESCRITA));
        $this->assertSame('pending_mandatory', $this->bonusOf($outcome, self::ESCRITA)['status']);
        $reasons = array_column($this->domainExplanation($outcome, self::ESCRITA)['excluded'], 'reason');
        $this->assertContains('pending', $reasons);
    }

    #[Test]
    public function o_caso_da_demo_103_por_cento_sem_nivel_passa_a_100_por_cento_nivel_5(): void
    {
        $bands = [
            new ScaleBand(1, '0.000000', '19.499999'),
            new ScaleBand(2, '19.500000', '49.499999'),
            new ScaleBand(3, '49.500000', '69.499999'),
            new ScaleBand(4, '69.500000', '89.499999'),
            new ScaleBand(5, '89.500000', '100.000000'),
        ];
        $outcome = $this->calculate([
            $this->item('Q1', '100', '98'),
            $this->bonus('B', '5'),
        ], bands: $bands);

        $this->assertSame('100.000000', $outcome->normalizedValue);
        $this->assertSame(5, $outcome->scaleLevelId);
    }

    #[Test]
    public function um_bonus_sem_dominio_fica_identificado_na_explicacao(): void
    {
        $outcome = $this->calculate([
            $this->item('Q1', '10', '8'),
            new ScoreInput(instrumentId: 1, itemCode: 'B', pointsPossible: '2', state: ResultState::Assessed, pointsEarned: '2', isBonus: true, eligible: true, allocations: []),
        ]);

        $this->assertSame('80.000000', $outcome->normalizedValue);
        $entry = $outcome->explanation['bonus_without_domain'][0];
        $this->assertSame(['item' => 'B', 'instrument_id' => 1, 'reason' => 'no_domain'], array_intersect_key($entry, array_flip(['item', 'instrument_id', 'reason'])));
        $this->assertSame(0, bccomp($entry['unrouted'], '2', 10));
    }

    #[Test]
    public function um_desconto_sem_dominio_e_um_bonus_num_dominio_fora_do_perfil_tambem_ficam_identificados(): void
    {
        $outcome = $this->calculate([
            $this->item('Q1', '10', '8'),
            new ScoreInput(instrumentId: 1, itemCode: 'PEN', pointsPossible: '0', state: ResultState::Assessed, pointsEarned: '-3', isBonus: true, eligible: true, allocations: []),
            $this->item('B', '2', '2', bonus: true, allocations: [['domain_id' => 99, 'allocation_percent' => '50'], ['domain_id' => self::ESCRITA, 'allocation_percent' => '50']]),
        ]);

        $entries = collect($outcome->explanation['bonus_without_domain'])->keyBy('item');
        $this->assertSame('no_domain', $entries['PEN']['reason']);
        $this->assertSame(0, bccomp($entries['PEN']['unrouted'], '-3', 10));
        // Metade do bónus vai para um domínio que o perfil não pesa: é essa metade que não chega.
        $this->assertSame('domain_not_in_profile', $entries['B']['reason']);
        $this->assertSame(0, bccomp($entries['B']['unrouted'], '1', 10));
        // O resultado é o mesmo de antes: o que não chega não conta.
        $this->assertSame('90.000000', $outcome->normalizedValue);
    }

    #[Test]
    public function um_bonus_num_elemento_que_nao_se_aplica_ao_aluno_nao_conta(): void
    {
        $ineligible = new ScoreInput(instrumentId: 2, itemCode: 'B', pointsPossible: '5', state: ResultState::Assessed, pointsEarned: '5', isBonus: true, eligible: false, allocations: [['domain_id' => self::ESCRITA, 'allocation_percent' => '100']]);
        $outcome = $this->calculate([$this->item('Q1', '10', '6'), $ineligible]);

        $this->assertSame('60.000000', $this->domainValue($outcome, self::ESCRITA));
        $this->assertArrayNotHasKey('bonus', $this->domainExplanation($outcome, self::ESCRITA));
    }

    #[Test]
    public function um_bonus_por_corrigir_nao_conta_nem_cria_explicacao(): void
    {
        $outcome = $this->calculate([
            $this->item('Q1', '10', '6'),
            $this->item('B', '5', null, bonus: true, state: ResultState::Pending),
        ]);

        $this->assertSame('60.000000', $this->domainValue($outcome, self::ESCRITA));
        $this->assertArrayNotHasKey('bonus', $this->domainExplanation($outcome, self::ESCRITA));
    }

    #[Test]
    public function b2_falta_justificada_em_todas_as_normais_com_zero_so_a_injustificada(): void
    {
        $outcome = $this->calculate([
            $this->item('Q1', '10', null, state: ResultState::AbsentJustified),
            $this->bonus('B', '3'),
        ], absence: 'zero_unjustified_only');

        $this->assertNull($this->domainValue($outcome, self::ESCRITA));
        $this->assertSame('absent', $this->bonusOf($outcome, self::ESCRITA)['status']);
    }

    #[Test]
    public function b1_com_falta_a_zero_um_desconto_fica_no_piso(): void
    {
        $outcome = $this->calculate([
            $this->item('Q1', '10', null, state: ResultState::Absent),
            $this->deduction('PEN', '-2'),
        ], absence: 'zero_all');

        $this->assertSame('0.000000', $this->domainValue($outcome, self::ESCRITA));
        $this->assertTrue($this->bonusOf($outcome, self::ESCRITA)['floored_at_zero']);
    }

    #[Test]
    public function b1_bonus_e_desconto_no_mesmo_elemento_com_o_piso(): void
    {
        // 1/20, bónus 2 (margem 19 → aplica 2), desconto −5: 1 + 2 − 5 = −2 → 0.
        $outcome = $this->calculate([
            $this->item('Q1', '20', '1'),
            $this->bonus('B', '2'),
            $this->deduction('PEN', '-5'),
        ]);

        $this->assertSame('0.000000', $this->domainValue($outcome, self::ESCRITA));
        $bonus = $this->bonusOf($outcome, self::ESCRITA);
        $this->assertSame('2.0000', $bonus['applied']);
        $this->assertTrue($bonus['floored_at_zero']);
        // A soma simples (1 + 2 − 5 = −2) mais o ajuste dá o numerador (0).
        $this->assertSame(0, bccomp(bcadd('-2', $bonus['adjustment'], 10), '0', 10));
    }

    #[Test]
    public function um_desconto_num_elemento_sem_cotacao_normal_fica_no_piso_e_nao_tira_a_outro(): void
    {
        $outcome = $this->calculate([
            $this->item('Q1', '10', '6', instrument: 1),
            $this->deduction('PEN', '-2', instrument: 2),
        ]);

        $this->assertSame('60.000000', $this->domainValue($outcome, self::ESCRITA));
        $bonus = $this->bonusOf($outcome, self::ESCRITA, 2);
        $this->assertTrue($bonus['floored_at_zero']);
        $this->assertSame(0, bccomp($bonus['adjustment'], '2', 10));
    }

    #[Test]
    public function a_margem_nunca_fica_negativa_e_o_bonus_nunca_subtrai(): void
    {
        // Cotação baixada depois de lançar: 12 obtidos numa questão que agora vale 10. A margem
        // seria −2; fica 0, e o bónus não aplica nada (nem tira): 12/10 = 120 %, como sem bónus.
        $outcome = $this->calculate([
            $this->item('Q1', '10', '12'),
            $this->bonus('B', '3'),
        ]);

        $this->assertSame('120.000000', $this->domainValue($outcome, self::ESCRITA));
        $this->assertSame('0.0000', $this->bonusOf($outcome, self::ESCRITA)['applied']);
        $this->assertSame('applied', $this->bonusOf($outcome, self::ESCRITA)['status']);
    }

    #[Test]
    public function sem_bonus_nem_desconto_a_explicacao_e_o_valor_sao_os_da_v1_1(): void
    {
        // Propriedade: para composições aleatórias sem bónus, o valor é Σ obtido / Σ possível
        // (o cálculo da v1.1) e a explicação não ganha chaves novas.
        mt_srand(20261224);
        $states = [ResultState::Assessed, ResultState::Assessed, ResultState::Assessed, ResultState::Pending, ResultState::Absent, ResultState::NotApplicable, ResultState::Exempt];

        for ($run = 0; $run < 200; $run++) {
            $scores = [];
            $earned = '0';
            $possible = '0';

            for ($index = 0, $count = mt_rand(1, 8); $index < $count; $index++) {
                $points = (string) mt_rand(1, 20);
                $state = $states[array_rand($states)];
                $value = $state === ResultState::Assessed ? (string) mt_rand(0, (int) $points) : null;
                $scores[] = $this->item("Q{$index}", $points, $value, state: $state, instrument: mt_rand(1, 3));

                if ($state === ResultState::Assessed) {
                    $earned = bcadd($earned, $value ?? '0', 4);
                    $possible = bcadd($possible, $points, 4);
                }
            }

            $outcome = $this->calculate($scores);
            $explanation = $this->domainExplanation($outcome, self::ESCRITA);
            // D-3: o valor canónico arredonda a meio para cima a seis casas (antes truncava).
            $expected = bccomp($possible, '0', 4) === 0 ? null : bcadd(bcadd(bcmul(bcdiv($earned, $possible, 20), '100', 20), '0.0000005', 20), '0', 6);

            $this->assertSame($expected, $explanation['normalized_value'], "corrida {$run}");
            $this->assertArrayNotHasKey('bonus', $explanation);
            $this->assertArrayNotHasKey('bonus_without_domain', $outcome->explanation);

            // E o resultado inteiro (valores, explicação, avisos) é o da v1.1, byte a byte, salvo a
            // sexta casa dos valores canónicos, que a D-3 arredonda: aí a v1.2 está 0 ou 0,000001
            // acima da v1.1 (que truncava), e a proposta é a mesma.
            foreach (['exclude_all_warn', 'zero_all', 'zero_unjustified_only'] as $absence) {
                $rule = new CalculationRule(absenceMode: $absence, roundingMode: 'half_up', roundingScale: 0);
                $v11 = json_decode((string) json_encode((new CalculationEngineV11)->calculate($scores, [self::ESCRITA => '100'], $rule)), true);
                $v12 = json_decode((string) json_encode($this->engine->calculate($scores, [self::ESCRITA => '100'], $rule)), true);
                $this->assertSame($v12, $this->withCanonicalFrom($v11, $v12, "corrida {$run}, {$absence}"), "corrida {$run}, {$absence}");
            }
        }
    }

    #[Test]
    public function com_bonus_nenhum_dominio_passa_dos_100_e_os_dominios_sem_bonus_nao_mudam(): void
    {
        mt_srand(424242);

        for ($run = 0; $run < 200; $run++) {
            $scores = [];
            $withoutBonus = [];

            for ($index = 0, $count = mt_rand(1, 5); $index < $count; $index++) {
                $points = (string) mt_rand(1, 20);
                $domain = mt_rand(0, 1) === 0 ? self::ESCRITA : self::LEITURA;
                $normal = $this->item("Q{$index}", $points, (string) mt_rand(0, (int) $points), $domain, instrument: mt_rand(1, 2));
                $scores[] = $normal;
                $withoutBonus[] = $normal;
            }

            $bonusByElement = [1 => '0', 2 => '0'];

            for ($index = 0, $count = mt_rand(1, 3); $index < $count; $index++) {
                $points = (string) mt_rand(1, 5);
                $instrument = mt_rand(1, 2);
                $scores[] = $this->bonus("B{$index}", $points, self::ESCRITA, $instrument);
                $bonusByElement[$instrument] = bcadd($bonusByElement[$instrument], $points, 4);
            }

            $weights = [self::ESCRITA => '50', self::LEITURA => '50'];
            $with = $this->calculate($scores, $weights);
            $without = $this->calculate($withoutBonus, $weights);
            $escrita = $this->domainValue($with, self::ESCRITA);

            // Oráculo independente: por elemento, normal + min(bónus, margem), sobre a cotação normal.
            $earnedSum = '0';
            $possibleSum = '0';
            foreach ([1, 2] as $instrument) {
                $earned = '0';
                $possible = '0';
                foreach ($withoutBonus as $normal) {
                    if ($normal->instrumentId === $instrument && $normal->allocations[0]['domain_id'] === self::ESCRITA) {
                        $earned = bcadd($earned, (string) $normal->pointsEarned, 4);
                        $possible = bcadd($possible, $normal->pointsPossible, 4);
                    }
                }
                $margin = bcsub($possible, $earned, 4);
                $applied = bccomp($possible, '0', 4) > 0 ? (bccomp($bonusByElement[$instrument], $margin, 4) < 0 ? $bonusByElement[$instrument] : $margin) : '0';
                $earnedSum = bcadd($earnedSum, bcadd($earned, $applied, 4), 4);
                $possibleSum = bcadd($possibleSum, $possible, 4);
            }
            // D-3: o valor canónico arredonda a meio para cima a seis casas (antes truncava).
            $expected = bccomp($possibleSum, '0', 4) === 0 ? null : bcadd(bcadd(bcmul(bcdiv($earnedSum, $possibleSum, 20), '100', 20), '0.0000005', 20), '0', 6);

            $this->assertSame($expected, $escrita, "corrida {$run}");

            if ($escrita !== null) {
                $this->assertLessThanOrEqual(0, bccomp($escrita, '100', 6), "corrida {$run}");
            }

            $this->assertSame($this->domainValue($without, self::LEITURA), $this->domainValue($with, self::LEITURA), "corrida {$run}");
        }
    }

    /**
     * A v1.1 com os valores canónicos (`normalizedValue`, `normalized_value`) da v1.2, depois de
     * verificar que cada um está 0 ou 0,000001 acima do da v1.1 — a única diferença da D-3.
     *
     * @param  array<mixed>  $v11
     * @param  array<mixed>  $v12
     * @return array<mixed>
     */
    private function withCanonicalFrom(array $v11, array $v12, string $message): array
    {
        foreach ($v11 as $key => $value) {
            if (is_array($value) && is_array($v12[$key] ?? null)) {
                $v11[$key] = $this->withCanonicalFrom($value, $v12[$key], $message);

                continue;
            }

            if (in_array($key, ['normalizedValue', 'normalized_value'], true) && is_string($value) && is_string($v12[$key] ?? null)) {
                $this->assertContains(bcsub($v12[$key], $value, 6), ['0.000000', '0.000001'], "{$message}: {$key}");
                $v11[$key] = $v12[$key];
            }
        }

        return $v11;
    }
}
