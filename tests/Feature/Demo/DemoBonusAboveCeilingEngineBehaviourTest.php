<?php

namespace Tests\Feature\Demo;

use App\Support\Demo\DemoCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * O bónus acima da cotação máxima, CHAMADO DIRETAMENTE AO DemoCalculator (o
 * motor real, em memória). O pedido HTTP aceita o mesmo caso, como a pauta real.
 *
 * Desde o motor 1.2 (0.334.6) o bónus só conta até à margem do elemento no
 * domínio, por aluno. Este teste fixava o comportamento da v1.1 (Escrita a
 * 103,030303 %, sem nível) e falhou, como previsto, quando o teto entrou; com
 * ele saiu a validação temporária de entrada da demonstração.
 *
 * O n.º 18 com todas as cotações no máximo e os 2 pontos de bónus no «Texto de
 * opinião»: a Escrita e o global ficam nos 100 %, com nível.
 */
class DemoBonusAboveCeilingEngineBehaviourTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_engine_caps_the_bonus_at_one_hundred_percent(): void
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
        $this->assertSame('100.000000', $writing['normalized_value']);
        $this->assertSame('5', $writing['scale_level_code']);

        $this->assertSame('100.000000', $student['overall']['normalized_value']);
        $this->assertSame('5.000', $student['overall']['scale_value']);
        $this->assertSame('assessed', $student['overall']['result_state']);

        foreach ($student['domains'] as $domain) {
            $this->assertSame('100.000000', $domain['normalized_value'], "{$domain['name']} fica nos 100 %.");
            $this->assertSame('5', $domain['scale_level_code']);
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
