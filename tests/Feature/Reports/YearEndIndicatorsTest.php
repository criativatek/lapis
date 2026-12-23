<?php

namespace Tests\Feature\Reports;

use App\Domain\Reporting\SectionKey;
use App\Models\AssessmentMoment;
use App\Models\Report;
use App\Services\Reporting\Narrative\Phrase;
use App\Services\Reporting\YearEnd\YearEndIndicators;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Reports\Concerns\BuildsYearEndReports;
use Tests\TestCase;

/**
 * O INDICADOR ANUAL DA TURMA E A COMPARAÇÃO ENTRE DOMÍNIOS, no relatório do fim do ano.
 *
 * A média é a aritmética dos valores individuais guardados no encerramento (cada aluno com valor
 * conta uma vez, sem zeros para quem não tem); os domínios vêm com a cobertura, e só se faz
 * uma conclusão categórica quando todos têm resultado para exatamente os mesmos alunos.
 */
class YearEndIndicatorsTest extends TestCase
{
    use BuildsYearEndReports;
    use RefreshDatabase;

    private const DOMAIN_CAPTION = 'Avaliação contínua anual por domínio (de 6 alunos com avaliação contínua anual)';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpYearEnd();
    }

    private function body(Report $report, SectionKey $key): string
    {
        return (string) $this->section($report, $key)->body;
    }

    /** @return array<string, mixed>|null */
    private function table(Report $report, SectionKey $key, string $caption): ?array
    {
        return collect($this->tables($report, $key))->firstWhere('caption', $caption);
    }

    /** A média das cadeias guardadas, calculada à parte (bcmath), para comparar com o que o relatório diz. */
    private function expectedMean(array $values): string
    {
        $sum = '0';
        foreach ($values as $value) {
            $sum = bcadd($sum, (string) $value, 10);
        }

        return (string) Phrase::percentage(bcdiv($sum, (string) count($values), 10));
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $change */
    private function rewriteStudents(AssessmentMoment $moment, callable $change): AssessmentMoment
    {
        $this->rewriteSynthesis($moment, function (array $synthesis) use ($change): array {
            foreach ($synthesis['students'] as $index => $student) {
                $synthesis['students'][$index] = $change($student);
            }

            return $synthesis;
        });

        return $this->fresh($moment);
    }

    // ------------------------------------------------------- indicador anual

    #[Test]
    public function the_class_section_states_the_annual_mean_with_the_students_considered_and_the_partial_results(): void
    {
        $moment = $this->yearFinal();
        $values = array_column($this->synthesisStudents($moment), 'value');
        $partial = collect($this->synthesisStudents($moment))->filter(fn (array $student): bool => collect($student['units'])->contains(fn (array $unit): bool => $unit['value'] === null))->count();

        $report = $this->reportOn($moment, ['year_end_continuous'], 'class');
        $body = $this->body($report, SectionKey::YearEndContinuous);

        // O RESULTADO PRIMEIRO, o método numa nota no fim: a origem e o significado nunca desaparecem.
        $this->assertStringContainsString('A média da avaliação contínua anual da turma era de '.$this->expectedMean($values).' (6 alunos considerados).', $body);
        $this->assertStringEndsWith('Nota: a média da turma calcula-se a partir dos valores individuais registados no encerramento, contando cada aluno com resultado uma vez; os alunos sem resultado não entram nem contam como zero. Não é a média das classificações finais.', $body);
        $this->assertLessThan(strpos($body, 'Nota: a média da turma'), strpos($body, 'A média da avaliação contínua anual da turma era de'));

        $indicator = $this->table($report, SectionKey::YearEndContinuous, 'Indicador anual da turma');
        $this->assertSame(['Indicador', 'Valor'], $indicator['headers']);
        $this->assertSame(['Média da avaliação contínua anual', $this->expectedMean($values)], $indicator['rows'][0]);
        $this->assertSame(['Alunos considerados', '6'], $indicator['rows'][1]);
        $this->assertSame(['Alunos sem resultado', '0'], $indicator['rows'][2]);
        $this->assertGreaterThan(0, $partial, 'A demonstração deve ter resultados parciais.');
        $this->assertSame(['Resultados parciais (alunos com alguma unidade sem resultado)', (string) $partial], $indicator['rows'][3]);
    }

    #[Test]
    public function students_without_a_value_are_counted_apart_and_never_become_zero(): void
    {
        $moment = $this->yearFinal();
        $students = $this->synthesisStudents($moment);
        $blank = $students[0]['enrollment_id'];
        $moment = $this->rewriteStudents($moment, fn (array $student): array => $student['enrollment_id'] === $blank ? [...$student, 'value' => null] : $student);

        $values = array_column(array_filter($this->synthesisStudents($moment), fn (array $student): bool => $student['value'] !== null), 'value');
        $report = $this->reportOn($moment, ['year_end_continuous', 'final_synthesis'], 'class');
        $indicator = $this->table($report, SectionKey::YearEndContinuous, 'Indicador anual da turma');

        $this->assertCount(5, $values);
        $this->assertSame($this->expectedMean($values), $indicator['rows'][0][1], 'Média só dos que têm valor.');
        $this->assertSame(['Alunos considerados', '5'], $indicator['rows'][1]);
        $this->assertSame(['Alunos sem resultado', '1'], $indicator['rows'][2]);

        $recap = $this->body($report, SectionKey::FinalSynthesis);
        $this->assertStringContainsString('era de '.$this->expectedMean($values).' (5 alunos considerados; 1 aluno sem resultado', $recap);
        $this->assertStringContainsString('que não é a média das classificações finais', $recap);
    }

    #[Test]
    public function the_mean_keeps_the_full_precision_of_the_stored_values_and_only_rounds_on_presentation(): void
    {
        $moment = $this->yearFinal();
        $stored = ['66.45', '66.45', '66.40', '66.44', '66.46', '66.43'];
        $index = 0;
        $moment = $this->rewriteStudents($moment, function (array $student) use (&$index, $stored): array {
            return [...$student, 'value' => $stored[$index++]];
        });

        $report = $this->reportOn($moment, ['year_end_continuous'], 'class');

        // (66.45+66.45+66.40+66.44+66.46+66.43)/6 = 66.438333… → 66,4%
        $this->assertSame('66,4%', $this->table($report, SectionKey::YearEndContinuous, 'Indicador anual da turma')['rows'][0][1]);
        $this->assertSame('66.4383333333', YearEndIndicators::mean($stored));
    }

    #[Test]
    public function with_no_value_at_all_there_is_no_mean_and_nothing_is_zero(): void
    {
        $moment = $this->yearFinal();
        $moment = $this->rewriteStudents($moment, fn (array $student): array => [...$student, 'value' => null]);

        $report = $this->reportOn($moment, ['year_end_continuous', 'final_synthesis'], 'class');

        $this->assertStringContainsString('Nenhum aluno tem resultado de avaliação contínua anual registado no encerramento; não há média a apresentar.', $this->body($report, SectionKey::YearEndContinuous));
        $this->assertNull($this->table($report, SectionKey::YearEndContinuous, 'Indicador anual da turma'));
        $this->assertStringNotContainsString('A média da avaliação contínua anual', $this->body($report, SectionKey::FinalSynthesis));
    }

    #[Test]
    public function values_that_are_not_percentages_are_not_averaged(): void
    {
        $moment = $this->yearFinal();
        $first = $this->synthesisStudents($moment)[0]['enrollment_id'];
        $moment = $this->rewriteStudents($moment, fn (array $student): array => $student['enrollment_id'] === $first ? [...$student, 'value' => '4.5 / 5'] : $student);

        $report = $this->reportOn($moment, ['year_end_continuous'], 'class');

        $this->assertStringContainsString('A média da avaliação contínua anual não é apresentada', $this->body($report, SectionKey::YearEndContinuous));
        $this->assertNull($this->table($report, SectionKey::YearEndContinuous, 'Indicador anual da turma'));
    }

    #[Test]
    public function no_mean_of_final_classifications_is_ever_computed(): void
    {
        $moment = $this->yearFinal();
        $report = $this->reportOn($moment, ['year_end_continuous', 'final_synthesis'], 'class');
        $written = $this->everythingWritten($report);

        $this->assertStringNotContainsString('média das classificações finais é', $written);
        $this->assertStringNotContainsString('média das classificações finais atribuídas pelo professor é', $written);
    }

    // ------------------------------------------------------------- domínios

    #[Test]
    public function domains_are_listed_with_mean_and_coverage_and_a_ranking_only_for_the_same_students(): void
    {
        $moment = $this->yearFinal();
        $domains = array_column($moment->synthesis['domains'], 'name');
        $this->assertGreaterThanOrEqual(2, count($domains));
        [$first, $second] = $domains;

        // Todos os alunos com resultado nos dois domínios, médias distintas.
        $moment = $this->rewriteStudents($moment, function (array $student) use ($first, $second): array {
            foreach ($student['domains'] as $index => $reading) {
                $student['domains'][$index]['value'] = $reading['name'] === $first ? '80.0' : ($reading['name'] === $second ? '60.0' : $reading['value']);
            }

            return $student;
        });
        $report = $this->reportOn($moment, ['year_end_continuous'], 'class');
        $table = $this->table($report, SectionKey::YearEndContinuous, self::DOMAIN_CAPTION);

        $this->assertSame(['Domínio', 'Média da avaliação contínua', 'Alunos com resultado', 'Sem resultado'], $table['headers']);
        $this->assertSame([$first, '80%', '6', '0'], $table['rows'][0]);
        $this->assertSame([$second, '60%', '6', '0'], $table['rows'][1]);
        if (count($domains) === 2) {
            $this->assertStringContainsString("Nos domínios, todos com resultado para os mesmos 6 alunos, a média da avaliação contínua mais elevada é a de «{$first}», com 80%; a mais baixa é a de «{$second}», com 60%.", $this->body($report, SectionKey::YearEndContinuous));
        }
    }

    #[Test]
    public function the_same_number_of_students_is_not_the_same_students(): void
    {
        $moment = $this->yearFinal();
        [$first, $second] = array_column($moment->synthesis['domains'], 'name');
        $ids = array_column($this->synthesisStudents($moment), 'enrollment_id');

        // Cada domínio avaliou 5 alunos — mas não os mesmos.
        $moment = $this->rewriteStudents($moment, function (array $student) use ($first, $second, $ids): array {
            foreach ($student['domains'] as $index => $reading) {
                $missing = $reading['name'] === $first ? $ids[0] : ($reading['name'] === $second ? $ids[1] : null);
                $student['domains'][$index]['value'] = $student['enrollment_id'] === $missing ? null : '70.0';
            }

            return $student;
        });
        $report = $this->reportOn($moment, ['year_end_continuous'], 'class');
        $body = $this->body($report, SectionKey::YearEndContinuous);
        $table = $this->table($report, SectionKey::YearEndContinuous, self::DOMAIN_CAPTION);

        $this->assertSame('5', $table['rows'][0][2]);
        $this->assertSame('5', $table['rows'][1][2]);
        $this->assertStringContainsString('Os domínios têm resultado para conjuntos diferentes de alunos; por isso não se estabelece uma ordem entre eles.', $body);
        $this->assertStringNotContainsString('mais elevada', $body);
        $this->assertStringNotContainsString('mais baixa', $body);
    }

    #[Test]
    public function a_domain_without_any_result_says_so_and_is_not_ranked(): void
    {
        $moment = $this->yearFinal();
        [$first, $second] = array_column($moment->synthesis['domains'], 'name');
        $moment = $this->rewriteStudents($moment, function (array $student) use ($second): array {
            foreach ($student['domains'] as $index => $reading) {
                $student['domains'][$index]['value'] = $reading['name'] === $second ? null : '70.0';
            }

            return $student;
        });
        $report = $this->reportOn($moment, ['year_end_continuous'], 'class');
        $table = $this->table($report, SectionKey::YearEndContinuous, self::DOMAIN_CAPTION);
        $body = $this->body($report, SectionKey::YearEndContinuous);

        $this->assertSame([$first, '70%', '6', '0'], $table['rows'][0]);
        $this->assertSame([$second, 'Sem resultado', '0', '6'], $table['rows'][1]);
        $this->assertStringNotContainsString('mais elevada', $body);
        $this->assertStringNotContainsString('mais baixa', $body);
    }

    #[Test]
    public function equal_domain_means_are_not_ranked(): void
    {
        $moment = $this->yearFinal();
        $moment = $this->rewriteStudents($moment, function (array $student): array {
            foreach ($student['domains'] as $index => $reading) {
                $student['domains'][$index]['value'] = '70.0';
            }

            return $student;
        });
        $body = $this->body($this->reportOn($moment, ['year_end_continuous'], 'class'), SectionKey::YearEndContinuous);

        $this->assertStringNotContainsString('mais elevada', $body);
        $this->assertStringNotContainsString('mais baixa', $body);
    }
}
