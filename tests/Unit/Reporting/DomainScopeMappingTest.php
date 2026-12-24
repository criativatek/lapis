<?php

namespace Tests\Unit\Reporting;

use App\Services\Reporting\Source\ClassReportSource;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * A tabela de domínios dizia «Positivas 3 / 3» e «Sem resultado 6» na mesma linha: a média e as
 * menções eram as do ANO ATÉ AO MOMENTO (leitura acumulada), mas as contagens «com/sem resultado»
 * eram as do último período (sem registos nesse período, «sem resultado» de todos). A fonte passa
 * a contar, na leitura acumulada, os alunos com média acumulada — e guarda as do período à parte.
 */
class DomainScopeMappingTest extends TestCase
{
    /** @return array<string, mixed> */
    private function facts(string $kind): array
    {
        $cell = fn (int $domainId, ?string $accumulated): array => ['domain_id' => $domainId, 'accumulated_average' => $accumulated, 'weighted_average' => null];

        return [
            'primary' => ['kind' => $kind],
            // Gramática: nenhum aluno tem registos no período, mas três têm no ano. Leitura: todos, nos dois.
            'domains' => [
                ['domain_id' => 1, 'label' => 'Leitura', 'students_with_result' => 6, 'students_without_result' => 0],
                ['domain_id' => 2, 'label' => 'Gramática', 'students_with_result' => 0, 'students_without_result' => 6],
            ],
            'students' => array_map(fn (int $number): array => ['domains' => [$cell(1, '70'), $cell(2, $number <= 3 ? '60' : null)]], range(1, 6)),
        ];
    }

    private function map(array $facts): array
    {
        $source = (new ReflectionClass(ClassReportSource::class))->newInstanceWithoutConstructor();

        return (new \ReflectionMethod($source, 'domainCoverageOnPrimaryScope'))->invoke($source, $facts);
    }

    #[Test]
    public function the_accumulated_reading_counts_students_with_an_accumulated_result(): void
    {
        $domains = $this->map($this->facts('accumulated'))['domains'];

        $this->assertSame([6, 0], [$domains[0]['students_with_result'], $domains[0]['students_without_result']]);
        $this->assertSame([3, 3], [$domains[1]['students_with_result'], $domains[1]['students_without_result']]);
        // As do período não se perdem.
        $this->assertSame([0, 6], [$domains[1]['period_students_with_result'], $domains[1]['period_students_without_result']]);
    }

    #[Test]
    public function the_period_reading_is_left_exactly_as_the_statistics_counted_it(): void
    {
        $facts = $this->facts('period');

        $this->assertSame($facts, $this->map($facts));
    }
}
