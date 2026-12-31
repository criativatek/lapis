<?php

namespace Tests\Unit\Assessment;

use App\Services\Assessment\Ai\ClassAnalysisContext;
use App\Support\Privacy\AiPayloadSanitizer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What leaves the building when a class is read by the AI: ONLY AGGREGATED
 * VALUES OF THE CLASS.
 *
 * THE FIXTURE DELIBERATELY CARRIES IDENTIFIERS AND STUDENT ROWS. It is shaped
 * like a real `BuildClassStatistics::for()` payload — names, class numbers,
 * enrollment ids, per-student averages, a period label, a scale name — so the
 * assertions below can prove none of it travels. A clean fixture would prove
 * nothing.
 */
class ClassAnalysisContextTest extends TestCase
{
    /**
     * Twelve students with a result: Insuficiente 1, Suficiente 4, Bom 4, Muito Bom 3.
     *
     * @return array<string, mixed>
     */
    private function statistics(): array
    {
        $students = [];
        $names = ['Ana Sofia Melo', 'Bruno Alves', 'Carla Nunes', 'Diogo Sá', 'Eva Lima', 'Filipe Rocha',
            'Guida Matos', 'Hugo Paiva', 'Inês Barros', 'João Faria', 'Luísa Neves', 'Marco Teles'];

        foreach ($names as $index => $name) {
            $students[] = [
                'enrollment_id' => 901 + $index, 'name' => $name, 'class_number' => $index + 1,
                // A distinctive individual figure, so a leak would be visible.
                'primary_average' => (string) (31.37 + $index * 5.11), 'coverage_warning' => false,
                'band' => ['code' => 'S', 'label' => 'Suficiente', 'is_negative' => false],
                'evolution' => ['direction' => 'up', 'points' => '4.00'],
            ];
        }

        return [
            'selected_period' => ['id' => 3, 'ulid' => '01JABCDEFGHJKMNPQRSTVWXYZ0', 'label' => '2.º Período (13/01 a 27/03)', 'sequence' => 2],
            'primary' => ['kind' => 'accumulated', 'label' => 'Média Ponderada Acumulada'],
            'scale' => ['name' => 'Escala da Professora Ana', 'kind' => 'level', 'bands' => [
                ['label' => 'Insuficiente', 'sequence' => 1, 'is_negative' => true],
                ['label' => 'Suficiente', 'sequence' => 2, 'is_negative' => false],
                ['label' => 'Bom', 'sequence' => 3, 'is_negative' => false],
                ['label' => 'Muito Bom', 'sequence' => 4, 'is_negative' => false],
            ]],
            'summary' => [
                'students_total' => 13,
                'students_with_result' => 12,
                'students_without_result' => 1,
                'primary_average' => '61.2',
                'partial_coverage_count' => 4,
                'most_common_band' => ['scale_level_id' => 7, 'code' => 'S', 'label' => 'Suficiente', 'is_negative' => false],
                'success' => ['succeeded' => 11, 'failed' => 1, 'placed' => 12, 'rate' => '91.7', 'failure_rate' => '8.3'],
            ],
            'distribution' => [
                ['scale_level_id' => 5, 'code' => 'I', 'label' => 'Insuficiente', 'sequence' => 1, 'is_negative' => true, 'count' => 1, 'percentage' => '8.3'],
                ['scale_level_id' => 7, 'code' => 'S', 'label' => 'Suficiente', 'sequence' => 2, 'is_negative' => false, 'count' => 4, 'percentage' => '33.3'],
                ['scale_level_id' => 8, 'code' => 'B', 'label' => 'Bom', 'sequence' => 3, 'is_negative' => false, 'count' => 4, 'percentage' => '33.3'],
                ['scale_level_id' => 9, 'code' => 'MB', 'label' => 'Muito Bom', 'sequence' => 4, 'is_negative' => false, 'count' => 3, 'percentage' => '25.0'],
            ],
            'evolution' => [
                'progressed' => 7, 'stable' => 3, 'regressed' => 2, 'no_comparison' => 0,
                'comparable' => 12,
                'average_change' => '2.4',
                'percentages' => ['progressed' => '58.3', 'stable' => '25.0', 'regressed' => '16.7', 'no_comparison' => '0.0'],
            ],
            'domain_statistics' => [
                [
                    'domain_id' => 11, 'label' => 'Compreensão leitora', 'period_average' => '58.0',
                    'accumulated_average' => '60.0', 'evolution_average' => '1.5', 'students_with_result' => 12,
                    'students_without_result' => 0, 'partial_coverage_count' => 0, 'succeeded' => 9, 'placed' => 12,
                    'success_rate' => '75.0', 'qualitative_band' => ['code' => 'S', 'label' => 'Suficiente'],
                ],
                [
                    'domain_id' => 12, 'label' => 'Oralidade', 'period_average' => '70.0',
                    'accumulated_average' => '71.0', 'evolution_average' => '0.5', 'students_with_result' => 4,
                    'students_without_result' => 8, 'partial_coverage_count' => 0, 'succeeded' => 4, 'placed' => 4,
                    'success_rate' => '100.0', 'qualitative_band' => ['code' => 'B', 'label' => 'Bom'],
                ],
            ],
            'students' => $students,
        ];
    }

    private function rendered(?array $statistics = null): string
    {
        return ClassAnalysisContext::build($statistics ?? $this->statistics(), 'Português', '7.º')
            ->toPayload(new AiPayloadSanitizer)
            ->text;
    }

    #[Test]
    public function no_line_about_a_student_travels(): void
    {
        $context = ClassAnalysisContext::build($this->statistics(), 'Português', '7.º');
        $rendered = $context->toPayload(new AiPayloadSanitizer)->text;

        $this->assertArrayNotHasKey('Resultado por aluno', $context->fields());
        $this->assertDoesNotMatchRegularExpression('/\bAluno [A-Z]{1,2}\b/u', $rendered);

        // Not one individual average, and not the highest or the lowest.
        foreach ($this->statistics()['students'] as $student) {
            $this->assertStringNotContainsString(number_format((float) $student['primary_average'], 1, '.', ''), $rendered);
            $this->assertStringNotContainsString($student['name'], $rendered);
            $this->assertStringNotContainsString(explode(' ', $student['name'])[0], $rendered);
        }

        $this->assertFalse($context->toPayload(new AiPayloadSanitizer)->wasPseudonymised(), 'Nothing about a student was there to be replaced.');
    }

    #[Test]
    public function no_identifier_of_the_class_the_school_or_a_date_travels(): void
    {
        $rendered = $this->rendered();

        foreach (['901', '01JABCDEFGHJKMNPQRSTVWXYZ0', 'enrollment', 'class_number', '13/01', '27/03', '2.º Período', 'Escala da Professora', 'Professora Ana'] as $identifier) {
            $this->assertStringNotContainsString($identifier, $rendered);
        }

        // The period by its number, the scale by its kind and size.
        $this->assertStringContainsString('Período em análise: Período 2', $rendered);
        $this->assertStringContainsString('Escala: de níveis, com 4 níveis', $rendered);
        $this->assertStringContainsString('Dados enviados: apenas valores agregados da turma', $rendered);
    }

    #[Test]
    public function a_count_of_one_or_two_is_suppressed_and_the_next_smallest_is_withheld(): void
    {
        $distribution = ClassAnalysisContext::build($this->statistics(), 'Português', '7.º')->fields()['Distribuição pela escala'];

        // Insuficiente had 1: «menos de 3», without a percentage.
        $this->assertStringContainsString('Insuficiente: menos de 3 aluno(s) (nível negativo)', $distribution);
        // The smallest other cell (Muito Bom, 3) is withheld, so the 1 does not
        // come back by subtracting the others from the 12 with a result.
        $this->assertStringContainsString('Muito Bom: '.ClassAnalysisContext::WITHHELD.' aluno(s)', $distribution);
        // The rest travel, percentages to the unit.
        $this->assertStringContainsString('Suficiente: 4 aluno(s), 33%', $distribution);
        $this->assertStringNotContainsString('8.3', $distribution);
        $this->assertStringNotContainsString('25', $distribution);
    }

    #[Test]
    public function success_without_result_and_evolution_follow_the_same_rule(): void
    {
        $fields = ClassAnalysisContext::build($this->statistics(), 'Português', '7.º')->fields();

        // 11 succeeded, 1 did not: both hidden, and so is the rate.
        $this->assertSame(ClassAnalysisContext::SUPPRESSED, $fields['Sem sucesso (alunos)']);
        $this->assertSame(ClassAnalysisContext::WITHHELD, $fields['Com sucesso (alunos)']);
        $this->assertArrayNotHasKey('Taxa de sucesso (%)', $fields);
        // One student without a result: suppressed, and the class total is not sent.
        $this->assertSame(ClassAnalysisContext::SUPPRESSED, $fields['Alunos sem resultado']);
        $this->assertArrayNotHasKey('Alunos na turma', $fields);
        $this->assertSame('12', $fields['Alunos com resultado']);
        // Regressed 2 → suppressed; stable 3 (the smallest other) → withheld.
        $this->assertSame(ClassAnalysisContext::SUPPRESSED, $fields['Evolução: regrediram (alunos)']);
        $this->assertSame(ClassAnalysisContext::WITHHELD, $fields['Evolução: mantiveram (alunos)']);
        $this->assertSame('7', $fields['Evolução: progrediram (alunos)']);
    }

    #[Test]
    public function a_domain_with_fewer_than_five_results_shows_no_figure(): void
    {
        $domains = ClassAnalysisContext::build($this->statistics(), 'Português', '7.º')->fields()['Por domínio'];

        // «Compreensão leitora» is not a standard designation: «Domínio 1»; 9 of 12 → 75%.
        $this->assertStringContainsString('Domínio 1: média 58.0, acumulada 60.0, evolução 1.5, sucesso 75%, sem resultado 0', $domains);
        // «Oralidade» is standard, but only 4 results: no figure at all.
        $this->assertStringContainsString('Oralidade: menos de 5 resultados, valores não mostrados', $domains);
        $this->assertStringNotContainsString('70.0', $domains);
        $this->assertStringNotContainsString('Compreensão leitora', $domains);
    }

    #[Test]
    public function the_evolution_needs_five_comparable_students(): void
    {
        $statistics = $this->statistics();
        $statistics['evolution'] = ['progressed' => 3, 'stable' => 1, 'regressed' => 0, 'comparable' => 4, 'average_change' => '3.0'];

        $fields = ClassAnalysisContext::build($statistics, 'Português', '7.º')->fields();

        $this->assertSame('não mostrada (menos de 5 alunos comparáveis)', $fields['Evolução']);
        $this->assertArrayNotHasKey('Evolução: variação média (pontos percentuais)', $fields);
    }

    /**
     * EQUIVALENCE, BYTE FOR BYTE (rule 7). Two classes of 16 that differ only in
     * one student — in «Insuficiente» in one class, in «Muito Bom» in the other —
     * produce the same request: the first cell is suppressed and the second is
     * withheld in both, and so are the success counts that would tell them apart.
     */
    #[Test]
    public function a_difference_confined_to_protected_cells_leaves_the_request_identical(): void
    {
        $class = function (int $insufficient, int $veryGood): array {
            $statistics = $this->statistics();
            $counts = [$insufficient, 5, 6, $veryGood];

            foreach ($counts as $index => $count) {
                $statistics['distribution'][$index]['count'] = $count;
                $statistics['distribution'][$index]['percentage'] = number_format($count / 16 * 100, 1, '.', '');
            }

            $statistics['summary']['students_with_result'] = 16;
            $statistics['summary']['success'] = ['succeeded' => 16 - $insufficient, 'failed' => $insufficient, 'placed' => 16,
                'rate' => number_format((16 - $insufficient) / 16 * 100, 1, '.', ''), 'failure_rate' => '0'];
            $statistics['evolution']['comparable'] = 16;
            $statistics['evolution']['progressed'] = 11;

            return $statistics;
        };

        $one = $this->rendered($class(1, 4));
        $other = $this->rendered($class(2, 3));

        $this->assertSame($one, $other);
        $this->assertStringContainsString('Insuficiente: menos de 3 aluno(s)', $one);
        $this->assertStringContainsString('Muito Bom: '.ClassAnalysisContext::WITHHELD, $one);
        $this->assertStringNotContainsString('94', $one);
        $this->assertStringNotContainsString('88', $other);
    }

    #[Test]
    public function cells_follow_the_rule(): void
    {
        $this->assertSame([
            'a' => ['text' => '0', 'exact' => true],
            'b' => ['text' => ClassAnalysisContext::SUPPRESSED, 'exact' => false],
            'c' => ['text' => ClassAnalysisContext::WITHHELD, 'exact' => false],
            'd' => ['text' => '9', 'exact' => true],
        ], ClassAnalysisContext::cells(['a' => 0, 'b' => 2, 'c' => 4, 'd' => 9]));

        // Two suppressed cells protect each other: nothing more is withheld.
        $this->assertSame(['5', ClassAnalysisContext::SUPPRESSED, ClassAnalysisContext::SUPPRESSED],
            array_column(ClassAnalysisContext::cells([5, 1, 2]), 'text'));
    }

    #[Test]
    public function a_level_with_a_free_label_travels_by_its_number(): void
    {
        $statistics = $this->statistics();
        $statistics['distribution'][1]['label'] = 'Nível da turma do João';
        $statistics['scale']['bands'][1]['label'] = 'Nível da turma do João';
        $statistics['summary']['most_common_band']['label'] = 'Nível da turma do João';

        $rendered = $this->rendered($statistics);

        $this->assertStringNotContainsString('João', $rendered);
        $this->assertStringContainsString('Nível 2: 4 aluno(s), 33%', $rendered);
        $this->assertStringContainsString('Nível mais frequente: Nível 2', $rendered);
    }

    #[Test]
    public function a_field_added_to_the_read_model_later_does_not_leak_by_default(): void
    {
        $statistics = $this->statistics();
        $statistics['students'][0]['guardian_email'] = 'encarregado@exemplo.pt';
        $statistics['summary']['highest_student'] = '96.3';
        $statistics['school'] = 'Escola Básica de Exemplo';

        $rendered = $this->rendered($statistics);

        $this->assertStringNotContainsString('encarregado@exemplo.pt', $rendered);
        $this->assertStringNotContainsString('96.3', $rendered);
        $this->assertStringNotContainsString('Escola Básica', $rendered);
    }

    #[Test]
    public function a_teacher_authored_domain_name_containing_a_student_name_does_not_travel(): void
    {
        $statistics = $this->statistics();
        $statistics['domain_statistics'][0]['label'] = 'Apoio a Bruno Alves';

        $rendered = $this->rendered($statistics);

        $this->assertStringNotContainsString('Bruno', $rendered);
        $this->assertStringNotContainsString('Apoio a', $rendered);
        $this->assertStringContainsString('Por domínio: Domínio 1:', $rendered);
    }

    #[Test]
    public function free_domain_and_subject_names_leave_no_trace_and_give_the_same_payload(): void
    {
        $render = function (string $domain, string $subject): string {
            $statistics = $this->statistics();
            $statistics['domain_statistics'][0]['label'] = $domain;

            return ClassAnalysisContext::build($statistics, $subject, '7.º')->toPayload(new AiPayloadSanitizer)->text;
        };

        $sensitive = $render('Apoio psicopedagógico', 'Apoio tutorial específico');
        $ordinary = $render('Escrita criativa', 'Oficina de escrita');

        $this->assertSame($ordinary, $sensitive);
        $this->assertStringNotContainsString('Apoio', $sensitive);
        $this->assertStringContainsString('Domínio 1', $sensitive);
    }

    #[Test]
    public function a_standard_subject_travels_with_its_standard_spelling(): void
    {
        $payload = ClassAnalysisContext::build($this->statistics(), '  fisica e quimica a ', '10.º')
            ->toPayload(new AiPayloadSanitizer)->text;

        $this->assertStringContainsString('Disciplina: Física e Química A', $payload);
    }

    /**
     * THE MODE IS IN THE CODE, not in a setting: the builder never reads the
     * student rows and builds no pseudonym map, so no configuration, plan or
     * provider can bring a per-student line back.
     */
    #[Test]
    public function the_builder_never_reads_the_student_rows(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3).'/app/Services/Assessment/Ai/ClassAnalysisContext.php');
        $code = (string) preg_replace('/\/\*.*?\*\/|\/\/[^\n]*/s', '', $source);

        $this->assertStringNotContainsString("['students']", $code);
        $this->assertStringNotContainsString('Pseudonyms::of', $code);
        $this->assertStringNotContainsString('Resultado por aluno', $code);
    }

    #[Test]
    public function a_missing_value_is_left_out_rather_than_invented(): void
    {
        $context = ClassAnalysisContext::build(['summary' => [], 'students' => []], 'Português', null);

        $this->assertArrayNotHasKey('Ano de escolaridade', $context->fields());
        $this->assertArrayHasKey('Disciplina', $context->fields());
    }
}
