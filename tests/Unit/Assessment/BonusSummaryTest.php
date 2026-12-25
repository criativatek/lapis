<?php

namespace Tests\Unit\Assessment;

use App\Domain\Assessment\CalculationEngine;
use App\Domain\Assessment\CalculationRule;
use App\Domain\Assessment\ScoreInput;
use App\Models\ResultState;
use App\Services\Assessment\BonusSummary;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * O resumo do bónus que a grelha mostra lê a explicação do motor e não recalcula nada.
 */
class BonusSummaryTest extends TestCase
{
    /**
     * @param  list<array{domain_id: int, allocation_percent: string}>  $allocations
     */
    private function item(string $code, string $possible, ?string $earned, bool $bonus = false, array $allocations = [['domain_id' => 1, 'allocation_percent' => '100']], ResultState $state = ResultState::Assessed): ScoreInput
    {
        return new ScoreInput(instrumentId: 1, itemCode: $code, pointsPossible: $possible, state: $state, pointsEarned: $earned, isBonus: $bonus, eligible: true, allocations: $allocations);
    }

    /**
     * @param  list<ScoreInput>  $scores
     * @return array<string, mixed>|null
     */
    private function summary(array $scores): ?array
    {
        $outcome = (new CalculationEngine)->calculate($scores, [1 => '50', 2 => '50'], new CalculationRule(absenceMode: 'exclude_all_warn', roundingMode: 'half_up', roundingScale: 0));

        return BonusSummary::fromExplanation($outcome->explanation);
    }

    #[Test]
    public function sem_bonus_nem_desconto_nao_ha_resumo(): void
    {
        $this->assertNull($this->summary([$this->item('Q1', '10', '7')]));
    }

    #[Test]
    public function soma_os_dominios_e_junta_a_questao_repartida_sem_repartir_o_aplicado(): void
    {
        $split = [['domain_id' => 1, 'allocation_percent' => '50'], ['domain_id' => 2, 'allocation_percent' => '50']];
        $summary = $this->summary([
            $this->item('L', '10', '10', allocations: [['domain_id' => 2, 'allocation_percent' => '100']]),
            $this->item('E', '10', '6'),
            $this->item('Q7', '2', '2', bonus: true, allocations: $split),
            $this->item('Q9', '2', '2', bonus: true),
        ]);

        $this->assertNotNull($summary);
        // Escrita: atribuído 1 + 2 = 3, margem 4 → 3; Leitura: atribuído 1, margem 0 → 0.
        $this->assertSame('4.0000', $summary['awarded']);
        $this->assertSame('3.0000', $summary['applied']);
        $this->assertSame('-1.000000', $summary['adjustment']);
        $this->assertSame([['item' => 'Q7', 'awarded' => '2.0000'], ['item' => 'Q9', 'awarded' => '2.0000']], $summary['items']);
        $this->assertSame([], $summary['states']);
    }

    #[Test]
    public function junta_as_razoes_sem_repetir_e_o_piso_do_desconto(): void
    {
        $summary = $this->summary([
            $this->item('Q1', '10', '1'),
            $this->item('Q2', '10', null, state: ResultState::Pending),
            $this->item('B', '2', '2', bonus: true),
            $this->item('PEN', '0', '-5', bonus: true),
        ]);

        $this->assertNotNull($summary);
        $this->assertSame(['pending_mandatory'], $summary['states']);
        $this->assertTrue($summary['floored_at_zero']);
        // Soma simples 1 + 2 − 5 = −2; conta 0 (bónus pendente, piso): ajuste +2.
        $this->assertSame('2.000000', $summary['adjustment']);
    }

    #[Test]
    public function um_bonus_sem_dominio_aparece_mesmo_sem_mais_nada(): void
    {
        $summary = $this->summary([$this->item('Q1', '10', '7'), $this->item('B', '2', '2', bonus: true, allocations: [])]);

        $this->assertNotNull($summary);
        $this->assertSame(['B'], $summary['without_domain']);
        // O bónus sem domínio não conta no motor: sai dos pontos que contam (12 lançados → 10).
        $this->assertSame('-2.000000', $summary['adjustment']);
    }

    #[Test]
    public function um_desconto_sem_dominio_tambem_nao_conta(): void
    {
        $summary = $this->summary([$this->item('Q1', '10', '7'), $this->item('PEN', '0', '-3', bonus: true, allocations: [])]);

        $this->assertNotNull($summary);
        $this->assertSame(['PEN'], $summary['without_domain']);
        // 7 − 3 lançados = 4; o motor ignora o desconto: conta 7, ajuste +3.
        $this->assertSame('3.000000', $summary['adjustment']);
    }
}
