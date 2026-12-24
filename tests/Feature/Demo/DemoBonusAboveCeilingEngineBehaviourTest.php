<?php

namespace Tests\Feature\Demo;

use App\Support\Demo\DemoCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * O bónus acima da cotação máxima, CHAMADO DIRETAMENTE AO DemoCalculator (o
 * motor real, em memória) — o pedido HTTP recusa este caso à entrada.
 *
 * Comportamento atual; a regra do teto (aprovada, lapis-31) vai mudá-lo. Este
 * teste falha de propósito quando o teto entrar e tem de ser revisto em
 * conjunto, retirando também a validação de entrada da demo
 * (`RecalculateDemoRequest::validateBonusCeiling`).
 *
 * O n.º 18 com todas as cotações no máximo e os 2 pontos de bónus no «Texto de
 * opinião»: a Escrita fica a 103,030303 % e sem nível (a última banda acaba em
 * 100 %), e o global a 100,606060 %, também sem nível nem valor na escala.
 */
class DemoBonusAboveCeilingEngineBehaviourTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_engine_today_lets_the_bonus_go_above_one_hundred_percent_without_a_level(): void
    {
        $cells = [];
        foreach (DemoCalculator::scenario()->data['instruments'] as $instrument) {
            if ($instrument['key'] === 'diag') {
                continue;
            }

            foreach ($instrument['items'] as $item) {
                $cells[$instrument['key']]['s18'][$item['code']] = $item['points'];
            }
        }
        $this->assertSame(2, $cells['opin']['s18']['B1'], 'O bónus vai no máximo: 2 pontos.');

        $result = app(DemoCalculator::class)->calculate(['cells' => $cells]);
        $student = $this->firstWhere($result['sheet']['students'], 'class_number', 18);
        $writing = $this->firstWhere($student['domains'], 'name', 'Escrita');
        $this->assertSame('103.030303', $writing['normalized_value']);
        $this->assertNull($writing['scale_level_id']);
        $this->assertNull($writing['scale_level_code']);

        $this->assertSame('100.606060', $student['overall']['normalized_value']);
        $this->assertNull($student['overall']['scale_level_id']);
        $this->assertNull($student['overall']['scale_value']);
        $this->assertSame('assessed', $student['overall']['result_state']);

        foreach ($student['domains'] as $domain) {
            if ($domain['name'] !== 'Escrita') {
                $this->assertSame('100.000000', $domain['normalized_value'], "{$domain['name']} fica nos 100 %.");
                $this->assertSame('5', $domain['scale_level_code']);
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function firstWhere(array $rows, string $key, mixed $value): array
    {
        foreach ($rows as $row) {
            if ($row[$key] === $value) {
                return $row;
            }
        }

        $this->fail("Nenhuma linha com {$key} = ".var_export($value, true).'.');
    }
}
