<?php

namespace Tests\Feature\Demo;

use App\Support\Demo\DemoScenario;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * O snapshot versionado da turma de demonstração — o que as páginas mostram.
 *
 * Os números vêm todos do motor real (ver DemoSnapshotGeneratorTest, que prova
 * que este ficheiro é exatamente o que o gerador produz). Aqui afirma-se que o
 * cenário continua PEDAGOGICAMENTE ESCLARECEDOR: os casos difíceis e as sete
 * situações que a demonstração existe para mostrar. Se um ajuste futuro do
 * motor fizer desaparecer uma delas, este teste falha e obriga a rever o
 * cenário conscientemente (resources/demo/LEIA-ME.md) — nunca a forçar um
 * resultado.
 */
class DemoSnapshotTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $snapshot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->snapshot = json_decode((string) file_get_contents(base_path('resources/demo/portugues-7.v1.snapshot.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>|null  $sheet
     * @return array<string, mixed>
     */
    private function student(string $key, ?array $sheet = null): array
    {
        $sheet ??= $this->snapshot['sheet'];
        $enrollmentId = array_search($key, $this->snapshot['student_keys'], true);
        $this->assertNotFalse($enrollmentId, "O aluno {$key} não está no snapshot.");

        foreach ($sheet['students'] as $student) {
            if ((string) $student['enrollment_id'] === (string) $enrollmentId) {
                return $student;
            }
        }

        $this->fail("O aluno {$key} não está na pauta.");
    }

    /**
     * @return array<string, mixed>
     */
    private function variation(string $key): array
    {
        foreach ($this->snapshot['variations'] as $variation) {
            if ($variation['key'] === $key) {
                return $variation;
            }
        }

        $this->fail("A variação {$key} não existe.");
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

    /**
     * @return list<array<string, mixed>>
     */
    private function allSheets(): array
    {
        return [$this->snapshot['sheet'], ...array_map(fn (array $variation): array => $variation['sheet'], $this->snapshot['variations'])];
    }

    #[Test]
    public function it_matches_the_versioned_scenario(): void
    {
        $this->assertSame(DemoScenario::load()->fingerprint(), $this->snapshot['scenario']['fingerprint']);
        $this->assertSame('lapis:demo:build', $this->snapshot['generator']);
    }

    #[Test]
    public function it_has_24_fictitious_students_5_domains_and_every_level_of_the_scale(): void
    {
        $this->assertCount(24, $this->snapshot['sheet']['students']);
        $this->assertCount(24, $this->snapshot['students']);
        $this->assertSame(['Oralidade', 'Leitura', 'Educação Literária', 'Escrita', 'Gramática'], array_column($this->snapshot['domains'], 'name'));
        $this->assertSame('Escala 1 a 5', $this->snapshot['scale']['name']);
        $this->assertCount(8, $this->snapshot['instruments']);

        foreach ($this->snapshot['students'] as $student) {
            $this->assertStringEndsWith('(fictício)', $student['name']);
        }

        $levels = array_unique(array_map(fn (array $student): ?string => $student['overall']['scale_level_code'], $this->snapshot['sheet']['students']));
        sort($levels);
        $this->assertSame(['1', '2', '3', '4', '5'], array_values($levels));
    }

    #[Test]
    public function no_result_goes_above_100_percent_and_every_result_has_a_level(): void
    {
        foreach ($this->allSheets() as $sheet) {
            foreach ($sheet['students'] as $student) {
                $this->assertNotNull($student['overall']['normalized_value'], $student['name']);
                $this->assertLessThanOrEqual(100.0, (float) $student['overall']['normalized_value'], $student['name']);
                $this->assertNotNull($student['overall']['scale_level_code'], "{$student['name']} ficou sem nível.");

                foreach ($student['domains'] as $domain) {
                    if ($domain['normalized_value'] === null) {
                        continue;
                    }

                    $this->assertLessThanOrEqual(100.0, (float) $domain['normalized_value'], "{$student['name']} / {$domain['name']}");
                    $this->assertNotNull($domain['scale_level_code'], "{$student['name']} / {$domain['name']} ficou sem nível.");
                }
            }
        }
    }

    #[Test]
    public function the_hard_cases_are_there(): void
    {
        // Ingresso tardio: o n.º 24 tem resultado, sem zeros nos elementos anteriores à matrícula.
        $late = $this->student('s24');
        $this->assertNotNull($late['overall']['normalized_value']);
        $this->assertFalse($late['overall']['has_coverage_warning']);
        $earlier = collect($late['domains'])->flatMap(fn (array $domain): array => $domain['elements'])
            ->filter(fn (array $element): bool => $element['applied_on'] < '2026-11-05');
        $this->assertNotEmpty($earlier);
        foreach ($earlier as $element) {
            $this->assertFalse($element['counted'], 'Um elemento anterior à matrícula entrou no cálculo.');
            $this->assertNull($element['points_earned'], 'Um elemento anterior à matrícula ganhou pontos (um zero).');
            $this->assertContains('not_applicable_to_enrollment', array_column($element['reasons'], 'reason'));
        }

        // Falta ao teste do período: resultado com aviso de cobertura.
        $absent = $this->student('s7');
        $this->assertTrue($absent['overall']['has_coverage_warning']);
        $this->assertNotNull($absent['overall']['normalized_value']);

        // «Não aplicável» na apresentação oral: a Oralidade é calculada sem ela.
        $notApplicable = $this->domain($this->student('s12'), 'Oralidade');
        $this->assertNotNull($notApplicable['normalized_value']);
        $oral = collect($notApplicable['elements'])->firstWhere('title', 'Apresentação oral');
        $this->assertFalse($oral['counted']);
        $this->assertContains('not_applicable', array_column($oral['reasons'], 'reason'));

        // O elemento diagnóstico não conta.
        $diagnostic = collect($this->snapshot['instruments'])->firstWhere('key', 'diag');
        $this->assertTrue($diagnostic['is_diagnostic']);
        $this->assertFalse($diagnostic['counts']);

        // Classificações pendentes: o serviço real recusa concluir o «Texto de opinião».
        $opinion = collect($this->snapshot['instruments'])->firstWhere('key', 'opin');
        $this->assertSame('in_correction', $opinion['status']);
        $this->assertGreaterThan(0, $opinion['pending']);
        $this->assertNotNull($opinion['completion_refused']);

        // Uma classificação por registar é «—», nunca zero.
        $pending = collect($this->domain($this->student('s2'), 'Escrita')['elements'])->firstWhere('title', 'Texto de opinião');
        $this->assertNull($pending['points_earned']);
        $this->assertFalse($pending['counted']);
        $this->assertContains('pending', array_column($pending['reasons'], 'reason'));
    }

    #[Test]
    public function situation_1_a_percentage_changes_without_the_level_changing(): void
    {
        $before = $this->student('s4');
        $after = $this->student('s4', $this->variation('concluir-correcao')['sheet']);

        $this->assertNotSame($before['overall']['normalized_value'], $after['overall']['normalized_value']);
        $this->assertSame($before['overall']['scale_level_code'], $after['overall']['scale_level_code']);
    }

    #[Test]
    public function situation_2_a_student_moves_from_level_2_to_level_3(): void
    {
        $this->assertSame('2', $this->student('s2')['overall']['scale_level_code']);
        $this->assertSame('3', $this->student('s2', $this->variation('concluir-correcao')['sheet'])['overall']['scale_level_code']);
    }

    #[Test]
    public function situation_3_the_proposed_classification_changes(): void
    {
        $this->assertSame('4', $this->student('s9')['overall']['scale_level_code']);
        $this->assertSame('3', $this->student('s9', $this->variation('concluir-correcao')['sheet'])['overall']['scale_level_code']);
    }

    #[Test]
    public function situation_4_other_weights_change_some_levels_and_not_others(): void
    {
        $sheet = $this->variation('outras-ponderacoes')['sheet'];
        $changedLevel = 0;
        $changedOnlyPercentage = 0;

        foreach (array_values($this->snapshot['student_keys']) as $key) {
            $before = $this->student($key)['overall'];
            $after = $this->student($key, $sheet)['overall'];

            if ($before['scale_level_code'] !== $after['scale_level_code']) {
                $changedLevel++;
            } elseif ($before['normalized_value'] !== $after['normalized_value']) {
                $changedOnlyPercentage++;
            }
        }

        $this->assertGreaterThanOrEqual(1, $changedLevel, 'Nenhum aluno muda de nível com as outras ponderações.');
        $this->assertGreaterThanOrEqual(1, $changedOnlyPercentage, 'Todos os alunos mudam de nível com as outras ponderações.');
        $this->assertSame('5', $this->student('s3')['overall']['scale_level_code']);
        $this->assertSame('4', $this->student('s3', $sheet)['overall']['scale_level_code']);
        $this->assertSame('3', $this->student('s18')['overall']['scale_level_code']);
        $this->assertSame('4', $this->student('s18', $sheet)['overall']['scale_level_code']);
    }

    #[Test]
    public function situation_5_an_absence_changes_the_coverage(): void
    {
        $before = $this->student('s11');
        $after = $this->student('s11', $this->variation('concluir-correcao')['sheet']);

        $this->assertFalse($before['overall']['has_coverage_warning']);
        $this->assertTrue($after['overall']['has_coverage_warning']);
    }

    #[Test]
    public function situation_6_a_bonus_raises_a_student_below_the_maximum(): void
    {
        $before = $this->student('s19');
        $after = $this->student('s19', $this->variation('concluir-correcao')['sheet']);

        $this->assertGreaterThan((float) $before['overall']['normalized_value'], (float) $after['overall']['normalized_value']);
        $this->assertLessThan(100.0, (float) $after['overall']['normalized_value']);
        $this->assertSame('4', $before['overall']['scale_level_code']);
        $this->assertSame('4', $after['overall']['scale_level_code']);
    }

    #[Test]
    public function situation_7_the_teacher_decision_differs_from_the_proposal_and_is_not_recorded(): void
    {
        $example = $this->snapshot['teacher_decision_example'];
        $proposal = $this->student($example['student']);

        $this->assertNotSame($proposal['overall']['scale_level_code'], $example['decided_level_code']);

        foreach ($this->allSheets() as $sheet) {
            foreach ($sheet['students'] as $student) {
                $this->assertNull($student['classification'], 'A demonstração não grava decisões: nenhuma classificação no snapshot.');
            }
        }
    }

    #[Test]
    public function completing_the_correction_is_accepted_by_the_real_service_in_that_example(): void
    {
        $opinion = collect($this->variation('concluir-correcao')['instruments'])->firstWhere('key', 'opin');

        $this->assertSame('completed', $opinion['status']);
        $this->assertSame(0, $opinion['pending']);
        $this->assertNull($opinion['completion_refused']);
    }
}
