<?php

namespace Tests\Feature\Reports;

use App\Domain\Reporting\SectionKey;
use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentKind;
use App\Models\Report;
use App\Models\ReportSection;
use App\Models\ReportStatus;
use App\Models\ReportTemplate;
use App\Models\ReportType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\Fluent\AssertableJson;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Reports\Concerns\BuildsYearEndReports;
use Tests\TestCase;

/**
 * Como nasce o relatório do fim do ano: o que vem selecionado, como se chama cada secção, e
 * onde as secções do fecho do ano NÃO existem. A criação é a mesma de sempre — o que muda é a
 * base (um momento «final do ano»).
 */
class YearEndCreationTest extends TestCase
{
    use BuildsYearEndReports;
    use RefreshDatabase;

    /** As secções que só dizem a estatística do último período. */
    private const LAST_PERIOD_STATISTICS = [
        'overall_assessment', 'class_distribution', 'domain_results', 'class_evolution',
    ];

    private const STUDENT_LAST_PERIOD_STATISTICS = [
        'student_synthesis', 'student_domain_performance', 'student_evolution', 'student_classification',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpYearEnd();
    }

    /** @return array<string, ReportSection> por chave */
    private function rows(Report $report): array
    {
        return $this->asTenant(fn (): array => ReportSection::query()->where('report_id', $report->id)->get()->keyBy('key')->all());
    }

    /** Cria um relatório SEM lista de secções (as de omissão). @param array<string, mixed> $extra */
    private function createDefault(AssessmentMoment $moment, string $type = 'class', array $extra = []): Report
    {
        $this->as()->post('/reports', [
            'type' => $type,
            'class_id' => $this->schoolClass()->id,
            'moment' => $moment->ulid,
            ...$extra,
        ])->assertSessionHasNoErrors()->assertRedirect();

        return $this->asTenant(fn (): Report => Report::query()->latest('id')->firstOrFail());
    }

    // ---------------------------------------------------- relatório do ano

    #[Test]
    public function a_period_template_arranges_but_does_not_decide_what_a_year_end_report_prints(): void
    {
        $moment = $this->yearFinal();
        $template = ReportTemplate::withoutGlobalScope('organization')->whereNull('organization_id')
            ->where('report_type', ReportType::SchoolClass->value)->where('is_default', true)->firstOrFail();

        // O modelo de sistema inclui as secções de período; a base do fim do ano manda nas inclusões.
        $this->assertContains('overall_assessment', array_column(array_filter($template->sections(), fn (array $section): bool => (bool) ($section['included'] ?? true)), 'key'));

        $rows = $this->rows($this->createDefault($moment, 'class', ['template' => $template->ulid]));

        $this->assertTrue($rows['year_end_continuous']->included);
        $this->assertFalse($rows['year_end_students']->included);
        foreach (self::LAST_PERIOD_STATISTICS as $key) {
            if (isset($rows[$key])) {
                $this->assertFalse($rows[$key]->included, "{$key} não pode vir ligada por um modelo de período num relatório anual.");
            }
        }
        $this->assertTrue($rows['final_synthesis']->included);
    }

    #[Test]
    public function an_explicit_list_of_sections_wins_over_the_year_end_defaults_even_with_a_template(): void
    {
        $moment = $this->yearFinal();
        $template = ReportTemplate::withoutGlobalScope('organization')->whereNull('organization_id')
            ->where('report_type', ReportType::SchoolClass->value)->where('is_default', true)->firstOrFail();

        $rows = $this->rows($this->createDefault($moment, 'class', [
            'template' => $template->ulid,
            'sections' => ['overall_assessment', 'year_end_students'],
        ]));

        // O professor escolheu: a estatística do período e a tabela nominal ficam ligadas; o resto, não.
        $this->assertTrue($rows['overall_assessment']->included);
        $this->assertTrue($rows['year_end_students']->included);
        $this->assertFalse($rows['year_end_continuous']->included);
        $this->assertFalse($rows['final_synthesis']->included);
    }

    #[Test]
    public function a_year_end_class_report_starts_with_the_annual_information_and_the_last_period_statistics_off(): void
    {
        $moment = $this->yearFinal();

        $rows = $this->rows($this->createDefault($moment));

        $this->assertTrue($rows['year_end_continuous']->included);
        $this->assertFalse($rows['year_end_students']->included, 'A tabela nominal fica desligada por omissão.');

        foreach (self::LAST_PERIOD_STATISTICS as $key) {
            $this->assertFalse($rows[$key]->included, "«{$key}» devia vir desligada num relatório do ano.");
        }

        // A síntese final já não repete uma estatística de período: recapitula o que o fecho do ano guardou.
        $this->assertTrue($rows['final_synthesis']->included);
        $this->assertSame('Síntese final e perspetivas', $rows['final_synthesis']->heading);

        // Os títulos identificam o período sem ambiguidade.
        $this->assertSame('Síntese da avaliação global — leitura estatística no fecho do 2.º Semestre', $rows['overall_assessment']->heading);
        $this->assertSame('Distribuição das classificações atribuídas — leitura estatística no fecho do 2.º Semestre', $rows['class_distribution']->heading);
        $this->assertSame('Análise dos resultados por domínio — leitura estatística no fecho do 2.º Semestre', $rows['domain_results']->heading);
        $this->assertSame('Evolução da turma — leitura estatística no fecho do 2.º Semestre', $rows['class_evolution']->heading);
        $this->assertSame('Registos do ano letivo', $rows['class_records']->heading);

        // O que não é só do último período mantém a sua omissão e o seu título.
        $this->assertTrue($rows['class_identification']->included);
        $this->assertSame('Identificação e caracterização da turma', $rows['class_identification']->heading);
    }

    #[Test]
    public function a_year_end_student_report_starts_with_the_annual_information_and_the_last_period_statistics_off(): void
    {
        $moment = $this->yearFinal();
        $enrollmentId = (int) $this->synthesisStudents($moment)[0]['enrollment_id'];

        $rows = $this->rows($this->createDefault($moment, 'student', ['enrollment_id' => $enrollmentId]));

        $this->assertTrue($rows['student_year_end']->included);

        foreach (self::STUDENT_LAST_PERIOD_STATISTICS as $key) {
            $this->assertFalse($rows[$key]->included, "«{$key}» devia vir desligada num relatório do ano.");
            $this->assertStringContainsString('leitura estatística no fecho do 2.º Semestre', $rows[$key]->heading);
        }

        $this->assertTrue($rows['final_synthesis']->included);
        $this->assertSame('Síntese final', $rows['final_synthesis']->heading);
    }

    #[Test]
    public function an_explicit_list_decides_what_is_included_but_the_headings_still_name_the_period(): void
    {
        $moment = $this->yearFinal();

        $rows = $this->rows($this->reportOn($moment, ['overall_assessment', 'year_end_continuous']));

        $this->assertTrue($rows['overall_assessment']->included);
        $this->assertSame('Síntese da avaliação global — leitura estatística no fecho do 2.º Semestre', $rows['overall_assessment']->heading);
        $this->assertFalse($rows['class_distribution']->included);
    }

    // ------------------------------------------- fora de um relatório do ano

    #[Test]
    public function the_year_end_sections_do_not_exist_in_a_report_on_a_period_final_moment(): void
    {
        $this->yearFinal();
        $periodFinal = $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()->where('kind', AssessmentMomentKind::PeriodFinal)->firstOrFail());

        foreach ([$this->createDefault($periodFinal), $this->reportOn($periodFinal, $this->everySection(ReportType::SchoolClass))] as $report) {
            $rows = $this->rows($report);

            foreach (['year_end_continuous', 'year_end_students', 'student_year_end'] as $key) {
                $this->assertArrayNotHasKey($key, $rows);
            }

            // E as secções de estatística do período mantêm o seu título e a sua omissão.
            $this->assertSame('Síntese da avaliação global', $rows['overall_assessment']->heading);
            $this->assertSame('Registos do período', $rows['class_records']->heading);
        }

        $this->assertTrue($this->rows($this->createDefault($periodFinal))['overall_assessment']->included);
    }

    #[Test]
    public function the_year_end_sections_do_not_exist_in_a_live_report(): void
    {
        $this->yearFinal();

        $this->as()->post('/reports', ['type' => 'class', 'class_id' => $this->schoolClass()->id])->assertSessionHasNoErrors()->assertRedirect();
        $live = $this->asTenant(fn (): Report => Report::query()->latest('id')->firstOrFail());
        $rows = $this->rows($live);

        $this->assertArrayNotHasKey('year_end_continuous', $rows);
        $this->assertArrayNotHasKey('year_end_students', $rows);
        $this->assertTrue($rows['overall_assessment']->included);
        $this->assertSame('Síntese da avaliação global', $rows['overall_assessment']->heading);

        // Nem pedindo-as expressamente: a secção não tem sentido sem o fecho do ano.
        $this->as()->post('/reports', ['type' => 'class', 'class_id' => $this->schoolClass()->id, 'sections' => ['year_end_continuous']])->assertRedirect();
        $this->assertArrayNotHasKey('year_end_continuous', $this->rows($this->asTenant(fn (): Report => Report::query()->latest('id')->firstOrFail())));
    }

    // -------------------------------------------- a página de criação e a ligação

    #[Test]
    public function the_creation_page_receives_the_year_end_catalogue_and_the_moment_kind(): void
    {
        $moment = $this->yearFinal();
        $class = $this->schoolClass();

        $this->as()->get("/reports/novo?type=class&class={$class->ulid}&momento={$moment->ulid}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('reports/Create')
                ->where('type', 'class')
                ->where('preselected.class_id', $class->id)
                ->has('catalogue', fn (AssertableJson $catalogue) => $catalogue->each(fn (AssertableJson $row) => $row
                    ->has('year_end_only')->has('year_end_included')->has('year_end_heading')->etc())
                    ->etc()));

        $catalogue = collect($this->as()->get("/reports/novo?type=class&class={$class->ulid}")->viewData('page')['props']['catalogue'])->keyBy('key');
        $this->assertTrue($catalogue['year_end_continuous']['year_end_only']);
        $this->assertTrue($catalogue['year_end_students']['year_end_only']);
        $this->assertFalse($catalogue['overall_assessment']['year_end_only']);
        $this->assertFalse($catalogue['overall_assessment']['year_end_included']);
        $this->assertStringContainsString('{period}', $catalogue['overall_assessment']['year_end_heading']);
        $this->assertNull($catalogue['class_identification']['year_end_included']);

        $context = $this->as()->getJson("/reports/contexto/{$class->ulid}")->assertOk()->json('moments');
        $this->assertSame('year_final', collect($context)->firstWhere('ulid', $moment->ulid)['kind']);
    }

    // ------------------------------------------------ documentos finalizados

    #[Test]
    public function a_finalized_student_report_is_unchanged_by_later_rectifications_and_classification_changes(): void
    {
        $moment = $this->yearFinal();
        $student = $this->synthesisStudents($moment)[0];
        $report = $this->reportOn($moment, ['student_year_end'], 'student', ['enrollment_id' => $student['enrollment_id']]);

        $this->as()->post("/reports/{$report->ulid}/finalizar")->assertRedirect();
        $report = $this->asTenant(fn (): Report => Report::query()->findOrFail($report->id));
        $this->assertSame(ReportStatus::Finalized, $report->status);

        $written = $this->everythingWritten($report);

        $this->rectifyWith($moment, 'Motivo qualquer sobre a Joana Fictícia.');
        $this->as()->get("/reports/{$report->ulid}")->assertOk();
        $this->as()->get("/reports/{$report->ulid}/pdf")->assertOk();
        $this->as()->get("/reports/{$report->ulid}/word")->assertOk();

        $after = $this->asTenant(fn (): Report => Report::query()->findOrFail($report->id));
        $this->assertSame($written, $this->everythingWritten($after));
        $this->assertSame($report->document_hash, $after->document_hash);
        $this->assertTrue($after->isIntact());
        $this->assertStringNotContainsString('retificad', (string) $this->section($after, SectionKey::StudentYearEnd)->body);
    }
}
