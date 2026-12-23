<?php

namespace Tests\Feature\Reports;

use App\Domain\Reporting\SectionCatalogue;
use App\Domain\Reporting\SectionKey;
use App\Models\AcademicPeriod;
use App\Models\Report;
use App\Models\ReportSection;
use App\Models\ReportType;
use App\Services\Reporting\DeriveReport;
use App\Services\Reporting\ReportCapabilities;
use App\Services\Reporting\ReportContext;
use App\Services\Reporting\YearEnd\YearEndIndicators;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Reports\Concerns\BuildsYearEndReports;
use Tests\TestCase;

/**
 * Os achados baixos e plausíveis da revisão independente da #379 (B1, B2, B3, P1), cada um no caso
 * que o revisor descreveu.
 */
class YearEndReviewFollowupsTest extends TestCase
{
    use BuildsYearEndReports;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpYearEnd();
    }

    private function heading(Report $report, SectionKey $key): string
    {
        return (string) $this->asTenant(fn () => ReportSection::query()->where('report_id', $report->id)->where('key', $key->value)->value('heading'));
    }

    #[Test]
    public function b1_a_report_derived_from_a_year_end_one_takes_the_headings_of_its_new_scope_and_keeps_the_teachers_own(): void
    {
        $source = $this->reportOn($this->yearFinal(), ['year_end_continuous', 'domain_results', 'class_distribution']);
        $this->assertStringContainsString('leitura estatística no fecho do', $this->heading($source, SectionKey::DomainResults));

        // O professor escreveu o seu próprio título numa secção: esse viaja.
        $this->asTenant(fn () => ReportSection::query()->where('report_id', $source->id)->where('key', SectionKey::ClassDistribution->value)->update(['heading' => 'A minha distribuição']));

        $period = $this->asTenant(fn (): AcademicPeriod => $this->schoolClass()->academicYear->periods()->where('sequence', 2)->firstOrFail());
        $derived = $this->asTenant(fn (): Report => app(DeriveReport::class)->derive($source->fresh(), $this->teacher, $period));

        $catalogue = collect(SectionCatalogue::for(ReportType::SchoolClass))->keyBy(fn ($definition) => $definition->key->value);
        $this->assertSame($catalogue[SectionKey::DomainResults->value]->heading, $this->heading($derived, SectionKey::DomainResults));
        $this->assertSame('A minha distribuição', $this->heading($derived, SectionKey::ClassDistribution));
    }

    #[Test]
    public function b2_each_domain_decides_its_own_comparability_whatever_the_order(): void
    {
        $students = [
            ['enrollment_id' => 1, 'value' => '70.0', 'units' => [], 'domains' => [['name' => 'Escrita', 'value' => '60.0'], ['name' => 'Leitura', 'value' => 'n/a']]],
            ['enrollment_id' => 2, 'value' => '80.0', 'units' => [], 'domains' => [['name' => 'Escrita', 'value' => '80.0'], ['name' => 'Leitura', 'value' => 'n/a']]],
        ];

        $first = YearEndIndicators::for($students, [['name' => 'Leitura'], ['name' => 'Escrita']]);
        $second = YearEndIndicators::for($students, [['name' => 'Escrita'], ['name' => 'Leitura']]);

        $mean = fn (array $indicators, string $name): ?string => collect($indicators['domains'])->firstWhere('name', $name)['mean'];

        // Um valor ilegível em «Leitura» não apaga a média de «Escrita», venha antes ou depois.
        $this->assertNotNull($mean($first, 'Escrita'));
        $this->assertSame($mean($first, 'Escrita'), $mean($second, 'Escrita'));
        $this->assertNull($mean($first, 'Leitura'));
        $this->assertFalse($first['domains_same_students']);
        $this->assertSame($first['mean'], $second['mean']);

        // Um nome repetido não identifica um só domínio: não se apresenta média nem se compara.
        $repeated = YearEndIndicators::for($students, [['name' => 'Escrita'], ['name' => 'Escrita']]);
        $this->assertNull($repeated['domains'][0]['mean']);
        $this->assertFalse($repeated['domains_same_students']);

        // Um nome numérico repetido («1», «2024») também se reconhece como repetido.
        $numeric = [['enrollment_id' => 1, 'value' => '70.0', 'units' => [], 'domains' => [['name' => '2024', 'value' => '60.0']]]];
        $numericRepeated = YearEndIndicators::for($numeric, [['name' => '2024'], ['name' => '2024']]);
        $this->assertNull($numericRepeated['domains'][0]['mean']);
        $this->assertNotNull(YearEndIndicators::for($numeric, [['name' => '2024']])['domains'][0]['mean']);
    }

    #[Test]
    public function b3_the_annual_sections_of_a_year_end_report_speak_of_the_academic_year(): void
    {
        $year = $this->reportOn($this->yearFinal(), ['year_end_continuous']);
        $context = fn (array $facts): ReportContext => new ReportContext($year, $facts, [], app(ReportCapabilities::class), now());

        // Fim de ano: as secções anuais (registos, medidas, aulas, assiduidade) leem o ano inteiro.
        $this->assertSame('no ano letivo', $context(['year_end' => ['available' => true]])->annualWhenClause());
        // Um momento que não é o fim do ano fica como estava.
        $this->assertSame('à data deste momento consolidado', $context(['year_end' => ['reason' => 'not_year_final']])->annualWhenClause());

        // E nenhuma secção anual do relatório do fim do ano diz «à data deste momento consolidado».
        foreach ([SectionKey::ClassRecords, SectionKey::InterventionsSummary] as $key) {
            $section = $this->reportOn($this->latestYearFinal(), [$key->value]);
            $this->assertStringNotContainsString('deste momento consolidado', (string) $this->section($section, $key)->body, $key->value);
        }
    }

    #[Test]
    public function p1_the_opening_never_says_more_students_have_a_reading_than_the_class_has(): void
    {
        $moment = $this->yearFinal();
        // O fecho guardou a avaliação de um aluno que já não está na leitura da turma (7 para 6).
        $this->rewriteSynthesis($moment, function (array $synthesis): array {
            $extra = $synthesis['students'][0];
            $extra['enrollment_id'] = 999999;
            $synthesis['students'][] = $extra;

            return $synthesis;
        });

        $body = (string) $this->section($this->reportOn($this->fresh($moment), ['year_end_continuous']), SectionKey::YearEndContinuous)->body;

        $this->assertStringNotContainsString('A turma tem 6 alunos; no encerramento do ano letivo (16/06/2027), 7', $body);
        $this->assertStringStartsWith('No encerramento do ano letivo (16/06/2027), havia avaliação contínua anual registada para 7 alunos.', $body);
    }

    #[Test]
    public function p1_the_same_count_from_a_different_population_is_not_presented_as_the_class(): void
    {
        $moment = $this->yearFinal();

        // O caso normal (os mesmos alunos) diz a dimensão da turma.
        $normal = (string) $this->section($this->reportOn($moment, ['year_end_continuous']), SectionKey::YearEndContinuous)->body;
        $this->assertStringStartsWith('A turma tem 6 alunos;', $normal);

        // 6 = 6, mas um dos seis do fecho não é aluno da leitura da turma (5 que frequentam + 1 que saiu).
        $this->rewriteSynthesis($moment, function (array $synthesis): array {
            $synthesis['students'][0]['enrollment_id'] = 999999;

            return $synthesis;
        });

        $body = (string) $this->section($this->reportOn($this->fresh($moment), ['year_end_continuous']), SectionKey::YearEndContinuous)->body;

        $this->assertStringNotContainsString('A turma tem', $body);
        $this->assertStringStartsWith('No encerramento do ano letivo (16/06/2027), havia avaliação contínua anual registada para 6 alunos.', $body);

    }
}
