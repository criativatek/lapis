<?php

namespace Tests\Unit\Reporting;

use App\Models\Report;
use App\Models\ReportScopeKind;
use App\Models\ReportType;
use App\Services\Reporting\ReportCapabilities;
use App\Services\Reporting\ReportContext;
use App\Services\Reporting\Sections\DomainResultsComposer;
use App\Services\Reporting\Sections\FinalSynthesisComposer;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * UM DOMÍNIO SEM AVALIAÇÃO NÃO É UM DOMÍNIO FRACO.
 *
 * «O melhor» e «o pior» domínio só se dizem entre domínios com a mesma cobertura: os que têm
 * resultados de menos alunos ficam à parte, com a sua contagem, e os que não têm nenhum dizem-se
 * «sem resultados». Nenhum limiar novo — só contagens.
 */
class DomainCoverageTest extends TestCase
{
    /**
     * A demonstração: seis alunos; Leitura e Escrita com os seis, Gramática com três e Educação
     * Literária com nenhum.
     *
     * @return list<array<string, mixed>>
     */
    private function demoDomains(): array
    {
        return [
            ['domain_id' => 1, 'label' => 'Leitura', 'period_average' => '80', 'accumulated_average' => '80', 'students_with_result' => 6, 'students_without_result' => 0, 'succeeded' => 6, 'placed' => 6, 'success_rate' => '100'],
            ['domain_id' => 2, 'label' => 'Escrita', 'period_average' => '60', 'accumulated_average' => '60', 'students_with_result' => 6, 'students_without_result' => 0, 'succeeded' => 4, 'placed' => 6, 'success_rate' => '66.7'],
            ['domain_id' => 3, 'label' => 'Gramática', 'period_average' => '30', 'accumulated_average' => '30', 'students_with_result' => 3, 'students_without_result' => 3, 'succeeded' => 3, 'placed' => 3, 'success_rate' => '100'],
            ['domain_id' => 4, 'label' => 'Educação Literária', 'period_average' => null, 'accumulated_average' => null, 'students_with_result' => 0, 'students_without_result' => 6, 'succeeded' => 0, 'placed' => 0, 'success_rate' => null],
        ];
    }

    #[Test]
    public function only_domains_with_the_same_coverage_are_called_highest_and_lowest(): void
    {
        $text = $this->domainResults(['domains' => $this->demoDomains()]);

        // Gramática (30%) é a média mais baixa, mas só tem três alunos: não é «o mais baixo» de ninguém.
        $this->assertStringContainsString('O resultado médio mais elevado registou-se em Leitura (80%) e o mais baixo em Escrita (60%).', $text);
        $this->assertStringNotContainsString('mais baixo em Gramática', $text);
        $this->assertStringContainsString('Gramática: resultados de 3 dos 6 alunos', $text);
        $this->assertStringContainsString('Sem resultados: Educação Literária.', $text);
        $this->assertStringContainsString('A ausência de resultados não corresponde a desempenho negativo.', $text);
        $this->assertStringNotContainsString('Educação Literária (', $text);
    }

    #[Test]
    public function with_fewer_than_two_domains_of_full_coverage_there_is_no_best_or_worst(): void
    {
        $domains = $this->demoDomains();
        $domains[1]['students_with_result'] = 4;
        $domains[1]['students_without_result'] = 2;

        $text = $this->domainResults(['domains' => $domains]);

        $this->assertStringNotContainsString('mais elevado', $text);
        $this->assertStringNotContainsString('mais baixo', $text);
        $this->assertStringContainsString('Escrita: resultados de 4 dos 6 alunos', $text);
        $this->assertStringContainsString('Gramática: resultados de 3 dos 6 alunos', $text);
    }

    #[Test]
    public function equal_coverage_below_the_class_size_says_who_is_in_the_averages(): void
    {
        $domains = [
            ['domain_id' => 1, 'label' => 'Leitura', 'period_average' => '80', 'students_with_result' => 4, 'students_without_result' => 2],
            ['domain_id' => 2, 'label' => 'Escrita', 'period_average' => '60', 'students_with_result' => 4, 'students_without_result' => 2],
        ];

        $text = $this->domainResults(['domains' => $domains]);

        $this->assertStringContainsString('O resultado médio mais elevado registou-se em Leitura', $text);
        $this->assertStringContainsString('Nos domínios comparados, os resultados dizem respeito a 4 dos 6 alunos; os restantes não têm resultado apurado, pelo que não entram nas respetivas médias.', $text);
    }

    #[Test]
    public function the_final_synthesis_never_compares_a_partial_domain(): void
    {
        $report = new Report;
        $report->type = ReportType::SchoolClass;
        $report->scope_kind = ReportScopeKind::Period;
        $report->scope_label = '1.º Semestre';

        $text = (string) (new FinalSynthesisComposer)->compose($this->context($report, [
            'summary' => ['primary_average' => '58.4', 'success' => ['placed' => 6, 'rate' => '83.3']],
            'domains' => $this->demoDomains(),
        ]))->body;

        $this->assertStringContainsString('Leitura', $text);
        $this->assertStringContainsString('Escrita', $text);
        $this->assertStringNotContainsString('Gramática', $text);
        $this->assertStringNotContainsString('Educação Literária', $text);
    }

    /** @param array<string, mixed> $facts */
    private function domainResults(array $facts): string
    {
        $report = new Report;
        $report->type = ReportType::SchoolClass;
        $report->scope_kind = ReportScopeKind::Period;
        $report->scope_label = '1.º Semestre';

        return (string) (new DomainResultsComposer)->compose($this->context($report, $facts))->body;
    }

    /** @param array<string, mixed> $facts */
    private function context(Report $report, array $facts): ReportContext
    {
        return new ReportContext(
            report: $report,
            facts: $facts,
            identity: [],
            capabilities: $this->createStub(ReportCapabilities::class),
            generatedOn: Carbon::parse('2027-06-30 12:00:00'),
        );
    }
}
