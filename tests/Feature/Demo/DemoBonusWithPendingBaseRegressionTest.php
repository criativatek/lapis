<?php

namespace Tests\Feature\Demo;

use App\Support\Demo\DemoScenario;
use App\Support\Demo\DemoSnapshot;
use App\Support\Demo\DemoSnapshotBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * R9 — «bónus registado com o item de base por registar».
 *
 * Desde o motor 1.2 (0.334.6, DEC-RESP-20261224-C/D) o bónus só conta com as
 * obrigatórias do elemento decididas. Este teste fixava o comportamento da v1.1 e
 * falhou, como previsto, quando a regra mudou.
 *
 * Uma variação NÃO PUBLICADA do cenário (não entra no snapshot nem nas páginas),
 * gerada pelo mesmo gerador, na mesma SQLite em memória isolada: o n.º 2 tem o
 * «Texto de opinião» (E1) por registar e recebe 1 ponto de bónus (B1). O bónus
 * fica registado mas não conta: o resultado global mantém-se em 46,558731 % (arredondado à 6.ª casa, D-3; era 46,558730 com a truncagem).
 */
class DemoBonusWithPendingBaseRegressionTest extends TestCase
{
    use RefreshDatabase;

    private const VARIATION = [
        'key' => 'r9-bonus-com-base-por-registar',
        'title' => 'R9 (não publicada)',
        'cells' => ['opin' => ['s2' => ['B1' => 1]]],
    ];

    #[Test]
    public function a_bonus_recorded_while_the_base_item_is_pending_does_not_count(): void
    {
        $result = app(DemoSnapshotBuilder::class)->unpublishedVariation(DemoScenario::load(), self::VARIATION);
        $enrollmentId = array_search('s2', $result['student_keys'], true);
        $this->assertNotFalse($enrollmentId);

        $before = $this->student($result['original'], (string) $enrollmentId);
        $after = $this->student($result['variation'], (string) $enrollmentId);

        $this->assertSame('46.558731', $before['overall']['normalized_value']);
        $this->assertSame('46.558731', $after['overall']['normalized_value']);
        $this->assertSame('2', $after['overall']['scale_level_code']);

        $opinion = collect($this->domain($after, 'Escrita')['elements'])->firstWhere('title', 'Texto de opinião');
        $this->assertNotNull($opinion);
        $this->assertTrue($opinion['counted'], 'O elemento continua a ser listado, com o bónus à espera da base.');
        $this->assertSame('0.0000', $opinion['points_earned']);
        $this->assertSame('0.0000', $opinion['points_possible']);
        $this->assertContains('pending', array_column($opinion['reasons'], 'reason'));
    }

    #[Test]
    public function the_regression_variation_is_not_published(): void
    {
        $this->assertNotContains(self::VARIATION['key'], DemoSnapshot::variationKeys());
        // No exemplo mostrado, o n.º 2 não tem bónus enquanto o texto está por registar.
        $this->assertArrayNotHasKey('B1', DemoScenario::load()->data['cells']['opin']['s2'] ?? []);
    }

    /**
     * @param  array<string, mixed>  $sheet
     * @return array<string, mixed>
     */
    private function student(array $sheet, string $enrollmentId): array
    {
        foreach ($sheet['students'] as $student) {
            if ((string) $student['enrollment_id'] === $enrollmentId) {
                return $student;
            }
        }

        $this->fail('O n.º 2 não está na pauta.');
    }

    /**
     * @param  array<string, mixed>  $student
     * @return array<string, mixed>
     */
    private function domain(array $student, string $name): array
    {
        foreach ($student['domains'] as $domain) {
            if ($domain['name'] === $name) {
                return $domain;
            }
        }

        $this->fail("O domínio {$name} não existe.");
    }
}
