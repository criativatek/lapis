<?php

namespace Tests\Feature\Demo;

use App\Models\User;
use App\Support\Demo\DemoCalculator;
use App\Support\Demo\DemoScenario;
use App\Support\Demo\DemoSnapshot;
use App\Support\Demo\DemoSnapshotBuilder;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Demo\Concerns\EnablesDemoClass;
use Tests\TestCase;

/**
 * PARIDADE MEMÓRIA vs BASE DE DADOS do recálculo livre (D-C3).
 *
 * Cada caso é semeado PELOS SERVIÇOS REAIS (ProfileBuilder, RecordScores,
 * CompleteCorrection…) na SQLite em memória isolada do gerador e lido pela
 * pauta real (`BuildEvaluationSheet`), e calculado em memória pelo
 * `DemoCalculator`. As duas pautas têm de ser IGUAIS, aluno a aluno e campo a
 * campo: valor exato, proposta, nível, domínios, avisos de cobertura e
 * elementos. Depois o mesmo caso vai pelo pedido HTTP (`POST
 * /demonstracao/recalcular`), para provar que o Form Request traduz as
 * alterações na mesma variação.
 *
 * SEM DATA PROVIDER: um ciclo explícito, com a contagem de casos e de alunos
 * comparados afirmada no fim — um caso que não corresse fazia o teste falhar.
 *
 * MySQL: NÃO APLICÁVEL. A guarda do gerador (DemoGeneratorConnection) só aceita
 * a SQLite em memória que ele cria; o lado «base de dados» desta paridade é
 * sempre essa SQLite, seja qual for a ligação dos testes.
 */
class DemoRecalculationParityTest extends TestCase
{
    use EnablesDemoClass, RefreshDatabase;

    private const EXPECTED_CASES = 10;

    #[Test]
    public function memory_and_database_agree_student_by_student_on_every_case(): void
    {
        $scenario = DemoScenario::load();
        $cases = $this->cases($scenario);
        $this->assertCount(self::EXPECTED_CASES, $cases);

        $databaseSheets = app(DemoSnapshotBuilder::class)->unpublishedVariations(
            $scenario,
            array_map(fn (array $case): array => $case['variation'], $cases),
        );
        $this->assertCount(self::EXPECTED_CASES, $databaseSheets);

        $calculator = app(DemoCalculator::class);
        $canonical = DemoSnapshot::load()['sheet'];
        $teacher = User::factory()->create();
        $casesCompared = 0;
        $studentsCompared = 0;

        foreach ($cases as $index => $case) {
            $database = $databaseSheets[$index];

            // Sem organização resolvida: o recálculo em memória não precisa de tenant.
            app(CurrentOrganization::class)->forget();
            $memory = $calculator->calculate($case['variation']);
            $this->assertFalse(app(CurrentOrganization::class)->isResolved(), "{$case['title']}: o recálculo resolveu uma organização.");

            $this->assertSame($database['domains'], $memory['sheet']['domains'], "{$case['title']}: os domínios da pauta diferem.");
            $this->assertSame($database['scale'], $memory['sheet']['scale'], "{$case['title']}: a escala difere.");
            $this->assertCount(24, $database['students']);
            $this->assertCount(count($database['students']), $memory['sheet']['students']);

            foreach ($database['students'] as $position => $databaseStudent) {
                $memoryStudent = $memory['sheet']['students'][$position];
                $label = "{$case['title']} · n.º {$databaseStudent['class_number']}";

                // O essencial primeiro, para a mensagem de falha dizer o que diverge.
                $this->assertSame($databaseStudent['overall']['normalized_value'], $memoryStudent['overall']['normalized_value'], "{$label}: valor exato.");
                $this->assertSame($databaseStudent['overall']['scale_level_code'], $memoryStudent['overall']['scale_level_code'], "{$label}: proposta.");
                $this->assertSame($databaseStudent['overall']['scale_value'], $memoryStudent['overall']['scale_value'], "{$label}: valor na escala.");
                $this->assertSame(
                    array_map(fn (array $domain): array => [$domain['normalized_value'], $domain['scale_level_code'], $domain['has_coverage_warning']], $databaseStudent['domains']),
                    array_map(fn (array $domain): array => [$domain['normalized_value'], $domain['scale_level_code'], $domain['has_coverage_warning']], $memoryStudent['domains']),
                    "{$label}: domínios.",
                );
                // E depois tudo: elementos, cobertura, campos a null.
                $this->assertSame($databaseStudent, $memoryStudent, "{$label}: a linha completa difere.");
                $studentsCompared++;
            }

            $this->assertSame($calculator->analyse($database), $memory['analysis'], "{$case['title']}: o resumo por domínio difere.");

            if ($case['changes_results']) {
                $this->assertNotSame($canonical['students'], $memory['sheet']['students'], "{$case['title']}: o caso não muda nada e não prova nada.");
            } else {
                $this->assertSame($canonical['students'], $memory['sheet']['students'], 'O caso canónico tem de reproduzir o snapshot.');
            }

            // O mesmo caso pelo pedido HTTP: o Form Request tem de dar a mesma variação.
            // O caso acima da cotação é a exceção: a demonstração recusa-o à entrada
            // (limitação temporária, RecalculateDemoRequest::validateBonusCeiling),
            // embora o motor o calcule — a paridade acima continua a cobri-lo.
            if ($case['refused_over_http']) {
                $this->actingAs($teacher)
                    ->postJson('/demonstracao/recalcular', $case['body'])
                    ->assertStatus(422)
                    ->assertJsonFragment(['Na demonstração, o bónus não pode levar um elemento acima da cotação máxima (limitação temporária da demonstração).']);
                $casesCompared++;

                continue;
            }

            $response = $this->actingAs($teacher)
                ->postJson('/demonstracao/recalcular', $case['body'])
                ->assertOk();
            $this->assertSame(
                json_decode((string) json_encode($memory['sheet']), true),
                $response->json('sheet'),
                "{$case['title']}: o pedido HTTP não deu a mesma pauta.",
            );

            $casesCompared++;
        }

        $this->assertSame(self::EXPECTED_CASES, $casesCompared);
        $this->assertSame(self::EXPECTED_CASES * 24, $studentsCompared);
    }

    #[Test]
    public function the_frame_weights_are_the_scenario_weights_as_the_column_returns_them(): void
    {
        $frame = DemoSnapshot::load()['calculation'];
        $domains = DemoSnapshot::load()['sheet']['domains'];

        $this->assertSame(['ORALIDADE', 'LEITURA', 'EDUCACAOLITERARIA', 'ESCRITA', 'GRAMATICA'], $frame['weight_order']);
        $this->assertSame(['20.0000', '25.0000', '20.0000', '20.0000', '15.0000'], array_column($domains, 'weight_percent'));
        $this->assertSame(['tcl', 'oral', 'obra', 'gram', 'opin', 'final', 'part'], DemoCalculator::editableInstrumentKeys(), 'A ficha diagnóstica nunca conta.');
    }

    #[Test]
    public function no_student_goes_above_one_hundred_percent_in_the_canonical_scenario(): void
    {
        foreach (DemoSnapshot::load()['sheet']['students'] as $student) {
            $this->assertNotNull($student['overall']['normalized_value']);
            $this->assertLessThanOrEqual(0, bccomp($student['overall']['normalized_value'], '100', 6), "N.º {$student['class_number']} passa de 100 %.");

            foreach ($student['domains'] as $domain) {
                if ($domain['normalized_value'] !== null) {
                    $this->assertLessThanOrEqual(0, bccomp($domain['normalized_value'], '100', 6), "N.º {$student['class_number']} passa de 100 % em {$domain['name']}.");
                }
            }
        }
    }

    /**
     * Os casos: o canónico e nove variações. Cada um na forma de variação do
     * cenário (a que o gerador lê) e na forma do pedido HTTP.
     *
     * @return list<array{title: string, variation: array<string, mixed>, body: array<string, mixed>, changes_results: bool, refused_over_http: bool}>
     */
    private function cases(DemoScenario $scenario): array
    {
        $allMaxima = [];
        foreach ($scenario->data['instruments'] as $instrument) {
            if ($instrument['key'] === 'diag') {
                continue;
            }

            foreach ($instrument['items'] as $item) {
                $allMaxima[$instrument['key']]['s18'][$item['code']] = $item['points'];
            }
        }

        $definitions = [
            ['O exemplo original', [], null, false],
            ['Outras ponderações (com decimais)', [], ['ORALIDADE' => '12.5', 'LEITURA' => '27.5', 'EDUCACAOLITERARIA' => '20', 'ESCRITA' => '25', 'GRAMATICA' => '15'], true],
            ['Falta a um teste inteiro', ['final' => ['s5' => ['Q1' => 'absent', 'Q2' => 'absent', 'Q3' => 'absent', 'Q4' => 'absent']]], null, true],
            ['«Não aplicável» fora do denominador', ['oral' => ['s3' => ['O1' => 'not_applicable']], 'part' => ['s10' => ['P1' => 'not_applicable']]], null, true],
            ['Entrada tardia: antes não conta, depois conta', ['tcl' => ['s24' => ['Q1' => 40, 'Q2' => 40, 'Q3' => 20]], 'part' => ['s24' => ['P1' => 3]]], null, true],
            ['Bónus com e sem a base', ['opin' => ['s2' => ['E1' => 18, 'B1' => 2], 's1' => ['B1' => 2], 's9' => ['B1' => 1.5]]], null, true],
            ['Células por registar', ['final' => ['s1' => ['Q1' => null, 'Q2' => null, 'Q3' => null, 'Q4' => null]], 'gram' => ['s6' => ['G1' => null]]], null, true],
            ['Zeros não são vazios', ['gram' => ['s4' => ['G1' => 0, 'G2' => 0, 'G3' => 0]], 'oral' => ['s12' => ['O1' => 0]]], null, true],
            ['Um domínio com ponderação 0 e pontos decimais', ['obra' => ['s7' => ['Q1' => 27.25, 'Q2' => 0.5]]], ['ORALIDADE' => '25', 'LEITURA' => '25', 'EDUCACAOLITERARIA' => '25', 'ESCRITA' => '25', 'GRAMATICA' => '0'], true],
            ['Todos os máximos e o bónus (acima de 100 % na Escrita)', $allMaxima, null, true],
        ];

        $cases = [];
        foreach ($definitions as [$title, $cells, $weights, $changesResults]) {
            $variation = ['cells' => $cells];
            if ($weights !== null) {
                $variation['domain_weights'] = $weights;
            }

            $cases[] = [
                'title' => $title,
                'variation' => $variation,
                'body' => $this->body($cells, $weights),
                'changes_results' => $changesResults,
                'refused_over_http' => str_starts_with($title, 'Todos os máximos'),
            ];
        }

        return $cases;
    }

    /**
     * @param  array<string, array<string, array<string, int|float|string|null>>>  $cells
     * @param  array<string, string>|null  $weights
     * @return array<string, mixed>
     */
    private function body(array $cells, ?array $weights): array
    {
        $list = [];
        foreach ($cells as $instrument => $rows) {
            foreach ($rows as $student => $row) {
                foreach ($row as $item => $value) {
                    $list[] = match (true) {
                        $value === null => ['instrument' => $instrument, 'student' => $student, 'item' => $item, 'state' => 'pending'],
                        is_string($value) => ['instrument' => $instrument, 'student' => $student, 'item' => $item, 'state' => $value],
                        default => ['instrument' => $instrument, 'student' => $student, 'item' => $item, 'state' => 'assessed', 'points' => $value],
                    };
                }
            }
        }

        $body = ['scenario' => 'portugues-7', 'cells' => $list];

        if ($weights !== null) {
            $body['weights'] = array_map(fn (string $weight): float => (float) $weight, $weights);
        }

        return $body;
    }
}
