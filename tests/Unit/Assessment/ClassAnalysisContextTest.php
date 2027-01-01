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
 * assertions below can prove none of it travels.
 */
class ClassAnalysisContextTest extends TestCase
{
    /**
     * Twelve students with a result and no small cell anywhere: three per level,
     * 9 with success and 3 without, evolution 6 / 3 / 3.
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
                'students_total' => 12,
                'students_with_result' => 12,
                'students_without_result' => 0,
                'primary_average' => '61.2',
                'partial_coverage_count' => 3,
                'most_common_band' => ['scale_level_id' => 7, 'code' => 'S', 'label' => 'Suficiente', 'is_negative' => false],
                'success' => ['succeeded' => 9, 'failed' => 3, 'placed' => 12, 'rate' => '75.0', 'failure_rate' => '25.0'],
            ],
            'distribution' => $this->bands([3, 3, 3, 3]),
            'evolution' => [
                'progressed' => 6, 'stable' => 3, 'regressed' => 3, 'no_comparison' => 0,
                'comparable' => 12,
                'average_change' => '2.4',
                'percentages' => ['progressed' => '50.0', 'stable' => '25.0', 'regressed' => '25.0', 'no_comparison' => '0.0'],
            ],
            'domain_statistics' => [
                [
                    'domain_id' => 11, 'label' => 'Compreensão leitora', 'period_average' => '58.4',
                    'accumulated_average' => '60.2', 'evolution_average' => '1.6', 'evolution_comparable_count' => 12,
                    'students_with_result' => 12, 'accumulated_students_with_result' => 12,
                    'students_without_result' => 0, 'partial_coverage_count' => 0, 'succeeded' => 9, 'placed' => 12,
                    'success_rate' => '75.0', 'qualitative_band' => ['code' => 'S', 'label' => 'Suficiente'],
                ],
                [
                    'domain_id' => 12, 'label' => 'Oralidade', 'period_average' => '70.3',
                    'accumulated_average' => '71.0', 'evolution_average' => '0.5', 'evolution_comparable_count' => 4,
                    'students_with_result' => 4, 'accumulated_students_with_result' => 4,
                    'students_without_result' => 8, 'partial_coverage_count' => 0, 'succeeded' => 4, 'placed' => 4,
                    'success_rate' => '100.0', 'qualitative_band' => ['code' => 'B', 'label' => 'Bom'],
                ],
            ],
            'students' => $students,
        ];
    }

    /**
     * @param  list<int>  $counts  Insuficiente, Suficiente, Bom, Muito Bom
     * @return list<array<string, mixed>>
     */
    private function bands(array $counts): array
    {
        $labels = ['Insuficiente', 'Suficiente', 'Bom', 'Muito Bom'];
        $total = max(1, array_sum($counts));
        $bands = [];

        foreach ($counts as $index => $count) {
            $bands[] = [
                'scale_level_id' => 5 + $index, 'code' => 'X'.$index, 'label' => $labels[$index], 'sequence' => $index + 1,
                'is_negative' => $index === 0, 'count' => $count, 'percentage' => number_format($count / $total * 100, 1, '.', ''),
            ];
        }

        return $bands;
    }

    /**
     * The statistics of a class whose levels are `$counts`, with the success the
     * levels imply (only the first level is negative).
     *
     * @param  list<int>  $counts
     * @return array<string, mixed>
     */
    private function withLevels(array $counts): array
    {
        $statistics = $this->statistics();
        $total = array_sum($counts);
        $statistics['distribution'] = $this->bands($counts);
        $statistics['summary']['students_with_result'] = $total;
        $statistics['summary']['success'] = ['succeeded' => $total - $counts[0], 'failed' => $counts[0], 'placed' => $total,
            'rate' => number_format(($total - $counts[0]) / max(1, $total) * 100, 1, '.', ''), 'failure_rate' => '0'];
        $statistics['evolution']['comparable'] = $total;
        $statistics['evolution']['progressed'] = $total - 6;

        return $statistics;
    }

    /** @return array<string, string> */
    private function fields(array $statistics): array
    {
        return ClassAnalysisContext::build($statistics, 'Português', '7.º')->fields();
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

        foreach ($this->statistics()['students'] as $student) {
            $this->assertStringNotContainsString(number_format((float) $student['primary_average'], 1, '.', ''), $rendered);
            $this->assertStringNotContainsString($student['name'], $rendered);
            $this->assertStringNotContainsString(explode(' ', $student['name'])[0], $rendered);
        }

        $this->assertFalse($context->toPayload(new AiPayloadSanitizer)->wasPseudonymised(), 'Nothing about a student was there to be replaced.');
    }

    /**
     * DIFFERENTIAL: the request is the same byte for byte whatever the student
     * rows say — complete, empty or rewritten. Nothing of them can travel.
     */
    #[Test]
    public function the_student_rows_change_nothing_in_the_request(): void
    {
        $complete = $this->statistics();
        $empty = $this->statistics();
        $empty['students'] = [];
        $rewritten = $this->statistics();

        foreach ($rewritten['students'] as $index => $student) {
            $rewritten['students'][$index] = [...$student, 'name' => 'Outro Nome '.$index, 'primary_average' => '99.9', 'band' => null, 'evolution' => null, 'coverage_warning' => true];
        }

        $this->assertSame($this->rendered($complete), $this->rendered($empty));
        $this->assertSame($this->rendered($complete), $this->rendered($rewritten));
    }

    #[Test]
    public function no_identifier_of_the_class_the_school_or_a_date_travels(): void
    {
        $rendered = $this->rendered();

        foreach (['901', '01JABCDEFGHJKMNPQRSTVWXYZ0', 'enrollment', 'class_number', '13/01', '27/03', '2.º Período', 'Escala da Professora', 'Professora Ana'] as $identifier) {
            $this->assertStringNotContainsString($identifier, $rendered);
        }

        $this->assertStringContainsString('Período em análise: Período 2', $rendered);
        $this->assertStringContainsString('Escala: de níveis, com 4 níveis', $rendered);
        $this->assertStringContainsString('Ano de escolaridade: 7.º ano', $rendered);
        $this->assertStringContainsString('Dados enviados: apenas valores agregados da turma', $rendered);
    }

    #[Test]
    public function the_school_year_travels_only_as_a_year(): void
    {
        foreach (['7.º B' => null, 'Turma do Bruno' => null, '7' => '7.º ano', ' 10.º ano ' => '10.º ano', '13' => null] as $typed => $expected) {
            $fields = ClassAnalysisContext::build($this->statistics(), 'Português', $typed)->fields();

            $this->assertSame($expected, $fields['Ano de escolaridade'] ?? null, $typed);
        }
    }

    #[Test]
    public function without_a_small_cell_the_figures_travel_rounded_to_the_unit(): void
    {
        $fields = $this->fields($this->statistics());

        $this->assertSame('61', $fields['Média da turma']);
        $this->assertStringContainsString('Insuficiente: 3 aluno(s), 25% (nível negativo)', $fields['Distribuição pela escala']);
        $this->assertSame('9', $fields['Com sucesso (alunos)']);
        $this->assertSame('3', $fields['Sem sucesso (alunos)']);
        $this->assertSame('75', $fields['Taxa de sucesso (%)']);
        $this->assertSame('6', $fields['Evolução: progrediram (alunos)']);
        $this->assertSame('2', $fields['Evolução: variação média (pontos percentuais)']);
        $this->assertSame('3', $fields['Resultados com cobertura parcial']);
        $this->assertSame('Suficiente', $fields['Nível mais frequente']);
        $this->assertStringNotContainsString('.', $fields['Distribuição pela escala']);
    }

    #[Test]
    public function a_small_cell_in_the_distribution_collapses_the_distribution_and_the_success(): void
    {
        $fields = $this->fields($this->withLevels([1, 5, 3, 3]));

        $this->assertSame(ClassAnalysisContext::COLLAPSED, $fields['Distribuição pela escala']);
        $this->assertSame(ClassAnalysisContext::COLLAPSED, $fields['Sucesso']);
        $this->assertArrayNotHasKey('Com sucesso (alunos)', $fields);
        $this->assertArrayNotHasKey('Taxa de sucesso (%)', $fields);
    }

    #[Test]
    public function a_small_cell_in_the_success_collapses_the_distribution_too(): void
    {
        $statistics = $this->statistics();
        // The levels look clean, but the classification says 1 without success.
        $statistics['summary']['success'] = ['succeeded' => 11, 'failed' => 1, 'placed' => 12, 'rate' => '91.7', 'failure_rate' => '8.3'];

        $fields = $this->fields($statistics);

        $this->assertSame(ClassAnalysisContext::COLLAPSED, $fields['Distribuição pela escala']);
        $this->assertSame(ClassAnalysisContext::COLLAPSED, $fields['Sucesso']);
    }

    #[Test]
    public function one_or_two_students_left_out_of_the_levels_collapse_the_distribution(): void
    {
        $statistics = $this->statistics();
        // 11 placed on the scale, 12 with a result: the complement is one student.
        $statistics['distribution'] = $this->bands([3, 3, 5, 0]);
        $statistics['summary']['success'] = ['succeeded' => 8, 'failed' => 3, 'placed' => 11, 'rate' => '72.7', 'failure_rate' => '27.3'];

        $this->assertSame(ClassAnalysisContext::COLLAPSED, $this->fields($statistics)['Distribuição pela escala']);

        $statistics['distribution'] = $this->bands([3, 3, 3, 3]);
        $statistics['summary']['students_with_result'] = 13;

        $this->assertSame(ClassAnalysisContext::COLLAPSED, $this->fields($statistics)['Distribuição pela escala']);
    }

    /**
     * EXHAUSTIVE. For every class over three or four levels (5 to 14 students), with
     * the students with a result equal to the levels or 1 to 3 fewer or more, and
     * the success taken from the levels or with 1 or 3 students left unclassified,
     * and the most frequent level computed as the read model computes it (none on a
     * tie): either nothing is small and the group travels, or NOT ONE NUMBER of the
     * distribution or of the success travels, nor the most frequent level — and
     * every collapsed request with the same students with a result is the SAME
     * request, whatever the hidden counts were.
     */
    #[Test]
    public function no_class_lets_a_small_count_through(): void
    {
        $checked = 0;
        $collapsed = [];

        foreach ([3, 4] as $levelCount) {
            for ($total = 5; $total <= 14; $total++) {
                foreach ($this->partitions($total, $levelCount) as $counts) {
                    foreach ([0, -3, -2, -1, 1, 2, 3] as $offset) {
                        foreach ([0, 1, 3] as $unclassified) {
                            foreach ([0, 1, 4] as $without) {
                                $withResult = $total + $offset;

                                if ($withResult < 5 || $unclassified > $total - $counts[0]) {
                                    continue;
                                }

                                $statistics = $this->classOf($counts, $withResult, $unclassified, $without);
                                $fields = $this->fields($statistics);
                                $successCounts = [$total - $counts[0] - $unclassified, $counts[0]];
                                $small = fn (int $n): bool => $n > 0 && $n < 3;
                                $expectCollapse = array_filter([...$counts, ...$successCounts], $small) !== []
                                    || $small(abs($withResult - $total)) || $small(abs($withResult - array_sum($successCounts)))
                                    || $small(abs($total - array_sum($successCounts)))
                                    || ($without >= 3 && ($small(abs($withResult + $without - $total)) || $small(abs($withResult + $without - array_sum($successCounts)))));
                                $label = $levelCount.' níveis '.implode(',', $counts)." com resultado {$withResult}, sem resultado {$without}, por classificar {$unclassified}";

                                if ($expectCollapse) {
                                    $this->assertSame(ClassAnalysisContext::COLLAPSED, $fields['Distribuição pela escala'], $label);
                                    $this->assertSame(ClassAnalysisContext::COLLAPSED, $fields['Sucesso'], $label);
                                    $this->assertArrayNotHasKey('Nível mais frequente', $fields, $label);
                                    $key = $levelCount.'|'.$withResult.'|'.$without;
                                    $collapsed[$key] ??= $this->rendered($statistics);
                                    $this->assertSame($collapsed[$key], $this->rendered($statistics), $label.': um pedido colapsado diferente de outro');
                                } else {
                                    $this->assertStringNotContainsString('menos de', $fields['Distribuição pela escala'], $label);
                                    $this->assertSame((string) $counts[0], $fields['Sem sucesso (alunos)'], $label);
                                }

                                $checked++;
                            }
                        }
                    }
                }
            }
        }

        $this->assertGreaterThan(10000, $checked);
    }

    /**
     * @return \Generator<list<int>>
     */
    private function partitions(int $total, int $parts): \Generator
    {
        if ($parts === 1) {
            yield [$total];

            return;
        }

        for ($first = 0; $first <= $total; $first++) {
            foreach ($this->partitions($total - $first, $parts - 1) as $rest) {
                yield [$first, ...$rest];
            }
        }
    }

    /**
     * A class with these level counts (the first negative), `$withResult` students
     * with a result, `$unclassified` students of the positive levels without a
     * classification, and the most frequent level as the read model has it.
     *
     * @param  list<int>  $counts
     * @return array<string, mixed>
     */
    private function classOf(array $counts, int $withResult, int $unclassified, int $without = 0): array
    {
        $statistics = $this->statistics();
        $labels = ['Insuficiente', 'Suficiente', 'Bom', 'Muito Bom'];
        $bands = array_slice($this->bands([...$counts, ...array_fill(0, 4 - count($counts), 0)]), 0, count($counts));
        $total = array_sum($counts);
        $statistics['distribution'] = $bands;
        $statistics['scale']['bands'] = array_slice($statistics['scale']['bands'], 0, count($counts));
        $statistics['summary']['students_with_result'] = $withResult;
        $statistics['summary']['students_without_result'] = $without;
        $succeeded = $total - $counts[0] - $unclassified;
        $statistics['summary']['success'] = ['succeeded' => $succeeded, 'failed' => $counts[0], 'placed' => $succeeded + $counts[0],
            'rate' => '50.0', 'failure_rate' => '50.0'];
        $highest = max($counts);
        $tied = array_keys($counts, $highest, true);
        $statistics['summary']['most_common_band'] = $highest === 0 || count($tied) > 1
            ? null
            : ['label' => $labels[$tied[0]], 'is_negative' => $tied[0] === 0];

        return $statistics;
    }

    #[Test]
    public function the_class_total_counts_when_the_students_without_a_result_travel(): void
    {
        // 10 + 4 = 14 in the class, 13 on the levels: exactly one never assessed.
        $statistics = $this->classOf([4, 5, 4], 10, 0, 4);
        $this->assertSame(ClassAnalysisContext::COLLAPSED, $this->fields($statistics)['Distribuição pela escala']);

        // «menos de 3» without a result: the class total is unknown, nothing follows from it.
        $statistics = $this->classOf([4, 4, 4], 12, 0, 1);
        $this->assertStringContainsString('Insuficiente: 4 aluno(s)', $this->fields($statistics)['Distribuição pela escala']);
        $this->assertSame('menos de 3', $this->fields($statistics)['Alunos sem resultado']);
    }

    /**
     * EQUIVALENCE, BYTE FOR BYTE (rule 7). Two classes that differ in one student
     * between a small cell and a large one produce the same request.
     */
    #[Test]
    public function a_difference_confined_to_a_small_cell_leaves_the_request_identical(): void
    {
        $this->assertSame($this->rendered($this->withLevels([1, 5, 3, 3])), $this->rendered($this->withLevels([2, 4, 3, 3])));
    }

    #[Test]
    public function the_evolution_follows_the_same_rule(): void
    {
        $statistics = $this->statistics();
        $statistics['evolution'] = [...$statistics['evolution'], 'progressed' => 8, 'stable' => 3, 'regressed' => 1];
        $this->assertSame(ClassAnalysisContext::COLLAPSED, $this->fields($statistics)['Evolução']);

        // 11 comparable of 12 with a result: one student without a comparison.
        $statistics = $this->statistics();
        $statistics['evolution'] = [...$statistics['evolution'], 'progressed' => 5, 'comparable' => 11];
        $this->assertSame(ClassAnalysisContext::COLLAPSED, $this->fields($statistics)['Evolução']);

        $statistics['evolution'] = ['progressed' => 3, 'stable' => 1, 'regressed' => 0, 'comparable' => 4, 'average_change' => '3.0'];
        $this->assertSame('não mostrada (menos de 5 alunos comparáveis)', $this->fields($statistics)['Evolução']);

        $statistics['evolution'] = ['progressed' => 0, 'stable' => 0, 'regressed' => 0, 'comparable' => 0, 'average_change' => null];
        $this->assertSame('sem comparação com o período anterior', $this->fields($statistics)['Evolução']);
    }

    #[Test]
    public function each_domain_figure_needs_five_students_behind_it(): void
    {
        $statistics = $this->statistics();
        // Twelve results now, but only one student with the domain in both periods.
        $statistics['domain_statistics'][0]['evolution_comparable_count'] = 1;
        $statistics['domain_statistics'][0]['accumulated_students_with_result'] = 4;
        $statistics['domain_statistics'][0]['succeeded'] = 11;

        $domains = $this->fields($statistics)['Por domínio'];

        $this->assertStringContainsString('Domínio 1: média 58, acumulada não mostrada, evolução não mostrada, sucesso não mostrado', $domains);
        $this->assertStringNotContainsString('1.6', $domains);
        $this->assertStringContainsString('Oralidade: menos de 5 resultados, valores não mostrados', $domains);
        $this->assertStringNotContainsString('70', $domains);

        $statistics['domain_statistics'][1] = [...$statistics['domain_statistics'][1], 'students_with_result' => 5, 'accumulated_students_with_result' => 5,
            'evolution_comparable_count' => 5, 'placed' => 5, 'succeeded' => 5, 'students_without_result' => 7];
        $this->assertStringContainsString('Oralidade: média 70, acumulada 71, evolução 1, sucesso 75% ou mais', $this->fields($statistics)['Por domínio']);
    }

    #[Test]
    public function a_partial_coverage_count_never_gives_back_one_or_two_students(): void
    {
        // One domain only, with figures: no second fact beside the partial count.
        $statistics = $this->withDomains([0]);
        $statistics['summary']['partial_coverage_count'] = 11;
        $this->assertArrayNotHasKey('Resultados com cobertura parcial', $this->fields($statistics));

        $statistics['summary']['partial_coverage_count'] = 1;
        $this->assertSame('menos de 3', $this->fields($statistics)['Resultados com cobertura parcial']);

        $statistics['summary']['students_without_result'] = 2;
        $this->assertSame('menos de 3', $this->fields($statistics)['Alunos sem resultado']);
        $this->assertArrayNotHasKey('Alunos na turma', $this->fields($statistics));
    }

    /**
     * Students without a result in a domain are among the ones with partial
     * coverage, so the two counts together would give a small one away: the
     * request is the same whatever a domain is missing.
     */
    #[Test]
    public function the_students_without_a_result_in_a_domain_never_travel(): void
    {
        $requests = [];

        foreach ([[0, 0], [2, 0], [3, 0], [4, 4], [7, 1]] as [$first, $second]) {
            $statistics = $this->withDomains([$first, $second]);
            $statistics['summary']['partial_coverage_count'] = 5;
            $requests[] = $rendered = $this->rendered($statistics);

            $this->assertStringNotContainsString('sem resultado', explode('Por domínio', $rendered, 2)[1]);
            $this->assertStringContainsString('Alunos sem resultado: 0', $rendered);
            $this->assertStringContainsString('Resultados com cobertura parcial: 5', $rendered);
        }

        $this->assertCount(1, array_unique($requests));
    }

    #[Test]
    public function the_class_without_result_count_travels_exact_or_as_less_than_three(): void
    {
        foreach ([0 => '0', 1 => 'menos de 3', 2 => 'menos de 3', 3 => '3', 4 => '4'] as $without => $expected) {
            $statistics = $this->withDomains([$without + 1]);
            $statistics['summary']['students_without_result'] = $without;

            $this->assertSame($expected, $this->fields($statistics)['Alunos sem resultado']);
        }
    }

    /**
     * Only the negative side is one apart (4 on the negative level, 3 without
     * success): 20 on the levels, 16 classified, 13 with success on 16 positive.
     */
    #[Test]
    public function the_negative_side_of_the_two_readings_never_differs_by_one_or_two(): void
    {
        $this->assertTwoReadings([4, 6, 5, 5], [13, 3], collapsed: true);
        $this->assertTwoReadings([4, 6, 5, 5], [12, 4], collapsed: false);
    }

    /**
     * Only the positive side is one apart (12 on the positive levels, 13 with
     * success): 8 on the negative level and 4 without success.
     */
    #[Test]
    public function the_positive_side_of_the_two_readings_never_differs_by_one_or_two(): void
    {
        $this->assertTwoReadings([8, 4, 4, 4], [13, 4], collapsed: true);
        $this->assertTwoReadings([8, 4, 4, 4], [12, 4], collapsed: false);
    }

    #[Test]
    public function the_comparable_students_are_compared_with_every_other_total(): void
    {
        // 16 with a result, 12 on the levels, 13 comparable: one apart.
        $statistics = $this->classOf([4, 4, 4], 16, 0);
        $statistics['evolution'] = [...$statistics['evolution'], 'progressed' => 7, 'stable' => 3, 'regressed' => 3, 'comparable' => 13];

        $fields = $this->fields($statistics);

        $this->assertStringContainsString('Insuficiente: 4 aluno(s)', $fields['Distribuição pela escala']);
        $this->assertSame(ClassAnalysisContext::COLLAPSED, $fields['Evolução']);
    }

    #[Test]
    public function a_domain_success_rate_always_travels_as_one_of_four_bands(): void
    {
        foreach (['0.0' => 'menos de 25%', '24.9' => 'menos de 25%', '25.0' => '25 a 49%', '49.9' => '25 a 49%',
            '50.0' => '50 a 74%', '74.9' => '50 a 74%', '75.0' => '75% ou mais', '100.0' => '75% ou mais'] as $rate => $band) {
            $statistics = $this->withDomains([0]);
            $statistics['domain_statistics'][0] = [...$statistics['domain_statistics'][0], 'succeeded' => 9, 'placed' => 12, 'success_rate' => (string) $rate];

            $this->assertStringEndsWith('sucesso '.$band, $this->fields($statistics)['Por domínio'], (string) $rate);
        }
    }

    /** «62%» can only be 5 in 8; «50 a 74%» is any number of students. */
    #[Test]
    public function a_domain_success_rate_travels_whatever_the_students_it_is_over(): void
    {
        $statistics = $this->withDomains([1, 3]);
        $statistics['summary']['students_with_result'] = 9;
        $statistics['summary']['partial_coverage_count'] = 3;
        $statistics['distribution'] = $this->bands([3, 3, 3, 0]);
        $statistics['summary']['success'] = ['succeeded' => 6, 'failed' => 3, 'placed' => 9, 'rate' => '66.7', 'failure_rate' => '33.3'];
        $statistics['evolution'] = [];

        foreach ([0 => [5, 8, '62.5'], 1 => [3, 6, '50.0']] as $index => [$succeeded, $placed, $rate]) {
            $statistics['domain_statistics'][$index] = [...$statistics['domain_statistics'][$index], 'succeeded' => $succeeded, 'placed' => $placed, 'success_rate' => $rate];
        }

        $domains = $this->fields($statistics)['Por domínio'];

        $this->assertSame(2, substr_count($domains, 'sucesso 50 a 74%'));
        $this->assertStringNotContainsString('62', $domains);
    }

    /**
     * 5 with a result and «menos de 3» without: «25 a 49%» needs 7 students or
     * more, so it would say that exactly 2 have no result.
     */
    #[Test]
    public function a_domain_success_band_never_fixes_the_students_without_a_result(): void
    {
        // [with a result, without, students the rate is over, succeeded, rate, what travels]
        $cases = [
            [5, 2, 7, 3, '42.9', 'não mostrado'],
            [5, 1, 8, 3, '37.5', 'não mostrado'],
            [5, 2, 5, 0, '0.0', 'menos de 25%'],
            [5, 2, 6, 3, '50.0', '50 a 74%'],
            [5, 2, 8, 8, '100.0', '75% ou mais'],
            [5, 3, 7, 3, '42.9', '25 a 49%'],
            [6, 2, 8, 3, '37.5', '25 a 49%'],
        ];

        foreach ($cases as [$withResult, $without, $placed, $succeeded, $rate, $expected]) {
            $statistics = $this->withDomains([$without]);
            $statistics['summary']['students_with_result'] = $withResult;
            $statistics['summary']['students_without_result'] = $without;
            $statistics['domain_statistics'][0] = [...$statistics['domain_statistics'][0], 'students_with_result' => 5,
                'succeeded' => $succeeded, 'placed' => $placed, 'success_rate' => $rate];

            $this->assertStringEndsWith('sucesso '.$expected, $this->fields($statistics)['Por domínio'], "{$withResult}/{$without}/{$placed}");
        }
    }

    #[Test]
    public function a_domain_success_rate_needs_five_students_behind_it(): void
    {
        foreach ([4 => 'não mostrado', 5 => '75% ou mais'] as $placed => $expected) {
            $statistics = $this->withDomains([0]);
            // No small cell either way: everyone succeeded.
            $statistics['domain_statistics'][0] = [...$statistics['domain_statistics'][0], 'succeeded' => $placed, 'placed' => $placed, 'success_rate' => '100.0'];

            $this->assertStringEndsWith('sucesso '.$expected, $this->fields($statistics)['Por domínio'], (string) $placed);
        }
    }

    /**
     * The smallest population of each band, recalculated from the floor and the
     * small cell: a band is withheld exactly when, beside «menos de 3» without a
     * result, that minimum fixes the count (the largest small count above the
     * students with a result, or more).
     */
    #[Test]
    public function the_withheld_band_follows_from_the_smallest_population_of_each_band(): void
    {
        $smallest = [];

        for ($placed = ClassAnalysisContext::MINIMUM_RESULTS_PER_FIGURE; $placed <= 40; $placed++) {
            for ($succeeded = 0; $succeeded <= $placed; $succeeded++) {
                if (! ClassAnalysisContext::hasSmall([$succeeded], $placed)) {
                    $smallest[$this->bandOfRate($succeeded, $placed)] ??= [$succeeded, $placed];
                }
            }
        }

        $this->assertCount(4, $smallest);
        $largestSmall = ClassAnalysisContext::SMALL_CELL - 1;
        $withheld = 0;

        foreach ($smallest as $band => [$succeeded, $placed]) {
            for ($withResult = ClassAnalysisContext::MINIMUM_STUDENTS_WITH_RESULT; $withResult <= 10; $withResult++) {
                $statistics = $this->withDomains([$largestSmall]);
                $statistics['summary']['students_with_result'] = $withResult;
                $statistics['summary']['students_without_result'] = $largestSmall;
                $statistics['domain_statistics'][0] = [...$statistics['domain_statistics'][0], 'succeeded' => $succeeded, 'placed' => $placed,
                    'success_rate' => number_format($succeeded / $placed * 100, 1, '.', '')];
                $fixes = $placed - $withResult >= $largestSmall;
                $withheld += (int) $fixes;

                $this->assertStringEndsWith('sucesso '.($fixes ? 'não mostrado' : $band), $this->fields($statistics)['Por domínio'], "{$band}, {$withResult}, mínimo {$placed}");
            }
        }

        $this->assertGreaterThan(0, $withheld);
    }

    private function bandOfRate(int $succeeded, int $placed): string
    {
        return match (true) {
            $succeeded * 4 < $placed => 'menos de 25%',
            $succeeded * 2 < $placed => '25 a 49%',
            $succeeded * 4 < $placed * 3 => '50 a 74%',
            default => '75% ou mais',
        };
    }

    /** 6 with a result, at most 4 in the domain, at most 2 partial: exactly 2. */
    #[Test]
    public function a_small_partial_coverage_is_omitted_beside_a_domain_without_figures_that_would_fix_it(): void
    {
        // [with a result, domain with result, partial, what travels]
        $cases = [
            [6, 4, 1, null],
            [6, 4, 2, null],
            [6, 0, 2, null],
            [9, 4, 2, null],
            [6, 6, 2, 'menos de 3'],
            [5, 4, 2, 'menos de 3'],
            [12, 4, 5, '5'],
        ];

        foreach ($cases as [$withResult, $domainWith, $partial, $expected]) {
            $statistics = $this->withDomains([0, 0]);
            $statistics['summary']['students_with_result'] = $withResult;
            $statistics['summary']['partial_coverage_count'] = $partial;
            $statistics['domain_statistics'][1]['students_with_result'] = $domainWith;

            $this->assertSame($expected, $this->fields($statistics)['Resultados com cobertura parcial'] ?? null, "{$withResult}/{$domainWith}/{$partial}");
        }
    }

    /**
     * PROPERTY, OVER RANDOM CLASSES (5 to 45 students, 1 to 5 domains, results
     * missing at random, some domains hardly assessed, some students who no
     * longer attend but count in the domains): simulate students, aggregate them
     * as the read model does, and read the request back. No difference between two
     * counts of the same students — sent, or derivable from what is sent — is 1 or
     * 2, and no domain's success band fixes the students outside it at 1 or 2.
     */
    #[Test]
    public function no_difference_between_sent_counts_is_one_or_two_in_random_classes(): void
    {
        mt_srand(20270101);

        $classes = 4000;
        $partialSent = $placedSent = $placedWithheld = $evolutionSent = $successSent = $partialGuarded = 0;

        for ($class = 0; $class < $classes; $class++) {
            [$statistics, $domains] = $this->randomClass();
            $fields = $this->fields($statistics);
            $label = 'turma '.$class.': '.json_encode($fields, JSON_UNESCAPED_UNICODE);
            $sent = fn (string $name): ?int => isset($fields[$name]) && ctype_digit($fields[$name]) ? (int) $fields[$name] : null;

            $withResult = $sent('Alunos com resultado');
            $without = $sent('Alunos sem resultado');
            $partial = $sent('Resultados com cobertura parcial');
            $comparable = $sent('Evolução: alunos comparáveis');
            $lines = $fields['Por domínio'] ?? '';

            $this->assertStringNotContainsString('sem resultado', $lines, $label);
            $this->assertNotContains($without, [1, 2], $label);
            $this->assertNotContains($partial, [1, 2], $label);

            // Every total of students the request gives or lets be derived.
            $totals = ['com resultado' => $withResult];

            if ($without !== null) {
                $totals['turma'] = $withResult + $without;
            }

            $cells = [];

            if ($fields['Distribuição pela escala'] !== ClassAnalysisContext::COLLAPSED) {
                preg_match_all('/: (\d+) aluno\(s\)/u', $fields['Distribuição pela escala'], $bandMatches);
                $bandCounts = array_map('intval', $bandMatches[1]);
                $totals['níveis'] = array_sum($bandCounts);
                $totals['sucesso'] = $sent('Com sucesso (alunos)') + $sent('Sem sucesso (alunos)');
                $cells = [...$bandCounts, $sent('Com sucesso (alunos)'), $sent('Sem sucesso (alunos)')];
                // The two readings of each side of the scale.
                $this->assertNotContains(abs($bandCounts[0] - $sent('Sem sucesso (alunos)')), [1, 2], $label);
                $this->assertNotContains(abs($totals['níveis'] - $bandCounts[0] - $sent('Com sucesso (alunos)')), [1, 2], $label);
                $placedSent++;
            } else {
                $placedWithheld++;
            }

            if ($comparable !== null) {
                $totals['comparáveis'] = $comparable;
                array_push($cells, $sent('Evolução: progrediram (alunos)'), $sent('Evolução: mantiveram (alunos)'), $sent('Evolução: regrediram (alunos)'));
                $evolutionSent++;
            }

            // Never a figure: one of the four bands, or nothing.
            preg_match_all('/sucesso ([^|]+?)(?= \||$)/u', $lines, $rates);
            $shown = array_values(array_filter($domains, fn (array $domain): bool => $domain['with'] >= 5));
            $this->assertCount(count($shown), $rates[1], $label);

            foreach ($shown as $index => $domain) {
                if ($rates[1][$index] === 'não mostrado') {
                    continue;
                }

                $this->assertSame($this->bandOfRate($domain['succeeded'], $domain['placed']), $rates[1][$index], $label);
                $successSent++;

                // Whatever the receiver can deduce from the band. The rate is over
                // the accumulated reading, so it may be over MORE students than have
                // a result: up to the class, as far as the request says how big it is.
                $possibleWithout = $without !== null ? [$without]
                    : ($fields['Alunos sem resultado'] === 'menos de 3' ? [1, 2] : []);
                $outside = $fits = [];

                foreach ($possibleWithout as $missing) {
                    for ($over = 5; $over <= $withResult + $missing; $over++) {
                        for ($succeeded = 0; $succeeded <= $over; $succeeded++) {
                            if (! ClassAnalysisContext::hasSmall([$succeeded], $over) && $this->bandOfRate($succeeded, $over) === $rates[1][$index]) {
                                $outside[] = $withResult - $over;
                                $fits[$missing] = true;
                            }
                        }
                    }
                }

                // Neither the students outside the domain, nor «menos de 3» without
                // a result, are left with only 1 or 2 as possible answers.
                if ($outside !== []) {
                    $this->assertNotEmpty(array_diff($outside, [1, 2]), $label.' '.json_encode($domain));
                }

                if ($without === null && $fits !== []) {
                    $this->assertCount(2, $fits, $label.' '.json_encode($domain));
                }
            }

            // A partial coverage of 1 or 2 never beside a domain that would fix it.
            $hidden = array_filter($domains, fn (array $domain): bool => $domain['with'] < 5);

            if ($hidden !== [] && $withResult >= 6) {
                $this->assertNotSame('menos de 3', $fields['Resultados com cobertura parcial'] ?? null, $label);
                $partialGuarded++;
            }

            foreach ($totals as $one) {
                foreach ($totals as $other) {
                    $this->assertNotContains(abs($one - $other), [1, 2], $label.' '.json_encode($totals));
                }
            }

            foreach ($cells as $cell) {
                $this->assertNotContains($cell, [1, 2], $label);
            }

            // The partial coverage against every total that contains those students.
            if ($partial !== null) {
                $partialSent++;

                foreach (['com resultado', 'turma', 'níveis'] as $name) {
                    if (isset($totals[$name]) && $totals[$name] >= $withResult) {
                        $this->assertNotContains($totals[$name] - $partial, [1, 2], $label.' '.$name);
                    }
                }
            }
        }

        // Not vacuous: each figure travels, and the scale is also withheld, often enough.
        foreach ([$partialSent, $placedSent, $placedWithheld, $evolutionSent, $successSent, $partialGuarded] as $times) {
            $this->assertGreaterThan(100, $times);
        }
    }

    /** @param  array{int, int}  $success  with and without */
    private function assertTwoReadings(array $levels, array $success, bool $collapsed): void
    {
        $statistics = $this->classOf($levels, array_sum($levels), 0);
        $statistics['summary']['success'] = ['succeeded' => $success[0], 'failed' => $success[1], 'placed' => array_sum($success),
            'rate' => '75.0', 'failure_rate' => '25.0'];
        $fields = $this->fields($statistics);

        $this->assertSame($collapsed, $fields['Distribuição pela escala'] === ClassAnalysisContext::COLLAPSED, implode(',', $success));
        $this->assertSame($collapsed, ($fields['Sucesso'] ?? null) === ClassAnalysisContext::COLLAPSED, implode(',', $success));
    }

    /**
     * The fixture with one domain per entry, each with that many students without
     * a result, and no domain success.
     *
     * @param  list<int>  $domainWithout
     * @return array<string, mixed>
     */
    private function withDomains(array $domainWithout): array
    {
        $statistics = $this->statistics();
        $domain = $statistics['domain_statistics'][0];
        $statistics['domain_statistics'] = [];

        foreach ($domainWithout as $index => $count) {
            $statistics['domain_statistics'][] = [...$domain, 'domain_id' => 11 + $index, 'label' => 'Tema '.$index,
                'students_without_result' => $count, 'succeeded' => 0, 'placed' => 0, 'success_rate' => null];
        }

        return $statistics;
    }

    /**
     * @return array{array<string, mixed>, list<array{with: int, placed: int, succeeded: int}>}
     */
    private function randomClass(): array
    {
        // Some very small classes: 5 with a result and 1 or 2 without.
        $tiny = mt_rand(1, 100) <= 10 ? mt_rand(1, 2) : 0;
        $size = $tiny > 0 ? 5 + $tiny : mt_rand(5, 45);
        $chance = fn (int $percent): bool => mt_rand(1, 100) <= $percent;
        // Often the same few students miss everything; sometimes domains differ.
        $absent = mt_rand(0, 2) === 0 ? 0 : mt_rand(0, intdiv($size, 3));
        $noise = [0, 0, 3, 15][mt_rand(0, 3)];
        $domainCount = mt_rand(1, 5);

        $results = [];
        for ($student = 0; $student < $size; $student++) {
            $results[] = $tiny > 0 ? $student >= $tiny : $student >= $absent && ! $chance($noise);
        }

        $withResult = count(array_filter($results));

        // Which students with a result lack each domain: they are partial, and so
        // are a few others (something else missing).
        $partial = [];
        $domains = $truth = [];

        for ($domain = 0; $domain < $domainCount; $domain++) {
            // Sometimes a domain hardly anyone was assessed in.
            $domainNoise = $tiny > 0 ? 0 : ($chance(8) ? 90 : ($chance(60) ? 0 : $noise + 5));
            $with = 0;

            foreach ($results as $student => $has) {
                if (! $has) {
                    continue;
                }

                if ($chance($domainNoise)) {
                    $partial[$student] = true;
                } else {
                    $with++;
                }
            }

            $placed = $chance($noise * 2) ? max(0, $with - mt_rand(0, 3)) : $with;
            $positive = $placed - ($chance(50) ? 0 : intdiv($placed, 3));

            // Students without a result may still carry an accumulated mention.
            foreach ($results as $has) {
                if (! $has && $chance($tiny > 0 ? 90 : 30)) {
                    $placed++;
                }
            }

            // Any success rate, the low ones included.
            if ($tiny > 0 || $chance(30)) {
                $positive = mt_rand(0, $placed);
            }
            // Students who no longer attend still count in the domains.
            if ($chance(25)) {
                $placed += mt_rand(1, 3);
                $positive += 1;
            }

            $truth[] = ['with' => $with, 'placed' => $placed, 'succeeded' => $positive];
            $domains[] = [
                'domain_id' => $domain + 1, 'label' => 'Tema '.$domain, 'period_average' => '60.0', 'accumulated_average' => '61.0',
                'evolution_average' => '1.0', 'evolution_comparable_count' => $with, 'students_with_result' => $with,
                'accumulated_students_with_result' => $with, 'students_without_result' => $size - $with,
                'succeeded' => $positive, 'placed' => $placed,
                'success_rate' => $placed === 0 ? null : number_format($positive / $placed * 100, 1, '.', ''),
            ];
        }

        // Levels over the accumulated reading, grades given close to it.
        $bandCounts = [0, 0, 0, 0];
        $succeeded = $failed = $comparable = 0;
        $moves = [0, 0, 0];
        $skew = [0, 0, 25, 60][mt_rand(0, 3)];

        foreach ($results as $student => $has) {
            if ($has && $chance($noise)) {
                $partial[$student] = true;
            }

            if (! $has && ! $chance(20)) {
                continue;
            }

            $level = $chance($skew) ? 2 : mt_rand(0, 3);
            $bandCounts[$level]++;

            if (! $chance($noise)) {
                ($chance($noise) ? $level !== 0 : $level === 0) ? $failed++ : $succeeded++;
            }

            if ($has && ! $chance($noise)) {
                $comparable++;
                $moves[mt_rand(0, 2)]++;
            }
        }

        $statistics = $this->statistics();
        $statistics['distribution'] = $this->bands($bandCounts);
        $statistics['summary'] = [
            'students_with_result' => $withResult,
            'students_without_result' => $size - $withResult,
            'primary_average' => '61.0',
            'partial_coverage_count' => count($partial),
            'most_common_band' => null,
            'success' => ['succeeded' => $succeeded, 'failed' => $failed, 'rate' => '50.0'],
        ];
        $statistics['evolution'] = ['progressed' => $moves[0], 'stable' => $moves[1], 'regressed' => $moves[2],
            'comparable' => $comparable, 'average_change' => '1.0'];
        $statistics['domain_statistics'] = $domains;

        return [$statistics, $truth];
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
        $this->assertStringContainsString('Nível 2: 3 aluno(s), 25%', $rendered);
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
        $this->assertStringNotContainsString('96', $rendered);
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
     * THE MODE IS IN THE CODE, not in a setting: the builder never mentions the
     * student rows and builds no pseudonym map.
     */
    #[Test]
    public function the_builder_never_reads_the_student_rows(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3).'/app/Services/Assessment/Ai/ClassAnalysisContext.php');
        $code = (string) preg_replace('/\/\*.*?\*\/|\/\/[^\n]*/s', '', $source);

        $this->assertStringNotContainsString('students\'', $code);
        $this->assertStringNotContainsString('students"', $code);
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
