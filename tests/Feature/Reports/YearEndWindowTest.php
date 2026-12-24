<?php

namespace Tests\Feature\Reports;

use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentKind;
use App\Models\Enrollment;
use App\Models\Report;
use App\Models\ReportSection;
use App\Models\ReportStatus;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Services\Reporting\MomentReportBasis;
use App\Services\Reporting\Source\ClassReportSource;
use App\Services\Reporting\Source\StudentReportSource;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * O RELATÓRIO DE FIM DE ANO FALA DO ANO LETIVO INTEIRO (ponto 7 do responsável).
 *
 * O momento `year_final` nasce com o intervalo da última unidade; a assiduidade, os registos,
 * as aulas e as medidas de um relatório sobre ele leem do início do ano letivo até à data de
 * referência. Os momentos de período continuam com o seu intervalo.
 *
 * E A INTEGRIDADE DOCUMENTAL (condições da coordenação): um relatório finalizado com a janela
 * antiga, ou com o título antigo de uma secção, apresenta-se e exporta-se exatamente como
 * foi emitido — mesmo documento, mesmo hash.
 */
class YearEndWindowTest extends TestCase
{
    use RefreshDatabase;

    protected User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-04 09:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test', 'name' => 'Ana Martins']);
        $this->seed(DemoDataSeeder::class);
    }

    private function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }

    private function as(): static
    {
        return $this->actingAs($this->teacher)->withSession(['organization_id' => $this->teacher->personalOrganization()->id]);
    }

    private function schoolClass(): SchoolClass
    {
        return $this->asTenant(fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail());
    }

    /** Guarda a Pauta do último período com o título do ano: cria o final da unidade E o do ano. */
    private function closeTheYear(): void
    {
        $this->travelTo(Carbon::parse('2027-06-20 10:00:00'));

        $class = $this->schoolClass();
        $period = $this->asTenant(fn () => $class->academicYear->periods()->where('sequence', 2)->firstOrFail());
        $title = $this->asTenant(fn (): string => app(CaptureEvaluationSheet::class)->yearFinalTitle($class->academicYear));

        $this->as()->post("/classes/{$class->ulid}/pauta-avaliacao/{$period->ulid}/guardar", [
            'moment_label' => $title,
            'effective_at' => '2027-06-16',
            'scope' => 'period',
            'consolidate_also' => true,
        ])->assertSessionHasNoErrors()->assertRedirect();
    }

    private function moment(AssessmentMomentKind $kind): AssessmentMoment
    {
        return $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()->where('kind', $kind)->orderByDesc('id')->firstOrFail());
    }

    private function yearStart(): string
    {
        return $this->asTenant(fn (): string => $this->schoolClass()->academicYear->starts_on->toDateString());
    }

    /** @param  array<string, mixed>  $extra */
    private function reportOn(AssessmentMoment $moment, string $type = 'class', array $extra = []): Report
    {
        $this->as()->post('/reports', [
            'type' => $type,
            'class_id' => $this->schoolClass()->id,
            'moment' => $moment->ulid,
            ...$extra,
        ])->assertSessionHasNoErrors()->assertRedirect();

        return $this->latestReport();
    }

    private function latestReport(): Report
    {
        return $this->asTenant(fn (): Report => Report::query()->latest('id')->firstOrFail());
    }

    private function report(Report $report): Report
    {
        return $this->asTenant(fn (): Report => Report::query()->findOrFail($report->id));
    }

    /** O documento visto, em PDF e em Word: o pedido funciona e nada se escreve. */
    private function openAndExport(Report $report): void
    {
        $this->as()->get("/reports/{$report->ulid}")->assertOk();
        $this->as()->get("/reports/{$report->ulid}/pdf")->assertOk();
        $this->as()->get("/reports/{$report->ulid}/word")->assertOk();
    }

    // --------------------------------------------------------------- a janela

    #[Test]
    public function the_year_final_window_starts_at_the_beginning_of_the_academic_year(): void
    {
        $this->closeTheYear();
        $year = $this->moment(AssessmentMomentKind::YearFinal);

        // O registo do momento não muda: continua a ter o intervalo da última unidade.
        $this->assertNotSame($this->yearStart(), $year->interval_starts_on->toDateString());

        $this->assertSame([$this->yearStart(), '2027-06-16'], app(MomentReportBasis::class)->window($year));
    }

    #[Test]
    public function a_period_final_keeps_its_own_interval(): void
    {
        $this->closeTheYear();
        $unit = $this->moment(AssessmentMomentKind::PeriodFinal);

        $this->assertSame(
            [$unit->interval_starts_on->toDateString(), $unit->reference_date->toDateString()],
            app(MomentReportBasis::class)->window($unit),
        );
    }

    #[Test]
    public function attendance_lessons_and_records_of_a_year_end_report_cover_the_whole_year(): void
    {
        $this->closeTheYear();
        $year = $this->moment(AssessmentMomentKind::YearFinal);

        $class = $this->reportOn($year);
        $facts = $this->asTenant(fn (): array => app(ClassReportSource::class)->factsFor($this->report($class)));
        $this->assertSame($this->yearStart(), $facts['attendance']['from']);
        $this->assertSame('2027-06-16', $facts['attendance']['to']);

        $enrollment = $this->asTenant(fn (): Enrollment => Enrollment::query()->where('class_id', $this->schoolClass()->id)->orderBy('id')->firstOrFail());
        $student = $this->reportOn($year, 'student', ['enrollment_id' => $enrollment->id]);
        $studentFacts = $this->asTenant(fn (): array => app(StudentReportSource::class)->factsFor($this->report($student)));
        $this->assertSame($this->yearStart(), $studentFacts['attendance']['from']);
    }

    // ------------------------------------------------- integridade documental

    #[Test]
    public function a_year_end_report_finalized_with_the_old_window_is_shown_and_exported_unchanged(): void
    {
        $this->closeTheYear();
        $year = $this->moment(AssessmentMomentKind::YearFinal);

        // Emitido ANTES da mudança: a janela antiga, a do último período.
        $this->app->instance(MomentReportBasis::class, new class extends MomentReportBasis
        {
            public function window(AssessmentMoment $moment): array
            {
                return [$moment->interval_starts_on->toDateString(), $moment->reference_date->toDateString()];
            }
        });

        $report = $this->reportOn($year);
        $this->as()->post("/reports/{$report->ulid}/finalizar")->assertSessionHasNoErrors()->assertRedirect();

        $issued = $this->report($report);
        $this->assertSame(ReportStatus::Finalized, $issued->status);
        $document = $issued->document;
        $hash = $issued->document_hash;

        // Depois da mudança.
        $this->app->forgetInstance(MomentReportBasis::class);
        $this->assertSame($this->yearStart(), app(MomentReportBasis::class)->window($year)[0]);

        $this->openAndExport($issued);

        $after = $this->report($report);
        $this->assertSame($hash, $after->document_hash);
        $this->assertEquals($document, $after->document);
        $this->assertTrue($after->isIntact());
    }

    #[Test]
    public function a_section_title_frozen_in_an_issued_document_never_follows_the_catalogue(): void
    {
        $this->closeTheYear();
        $year = $this->moment(AssessmentMomentKind::YearFinal);

        $report = $this->reportOn($year, 'class', ['sections' => ['class_identification', 'overall_assessment', 'class_distribution']]);

        // Um documento de antes: os títulos eram os de sempre, sem o período.
        $this->asTenant(fn () => ReportSection::query()->where('report_id', $report->id)->whereIn('key', ['overall_assessment', 'class_distribution'])->get()
            ->each(fn (ReportSection $section) => DB::table('report_sections')->where('id', $section->id)->update([
                'heading' => $section->key === 'overall_assessment' ? 'Síntese da avaliação global' : 'Distribuição das classificações atribuídas',
            ])));

        $this->as()->post("/reports/{$report->ulid}/finalizar")->assertSessionHasNoErrors()->assertRedirect();
        $issued = $this->report($report);
        $hash = $issued->document_hash;

        $this->openAndExport($issued);

        $after = $this->report($report);
        $this->assertSame($hash, $after->document_hash);
        $headings = array_column((array) ($after->document['sections'] ?? []), 'heading');
        $this->assertContains('Síntese da avaliação global', $headings);
        $this->assertContains('Distribuição das classificações atribuídas', $headings);

        // O ecrã do documento emitido mostra o título congelado, não o do catálogo.
        $props = $this->as()->get("/reports/{$report->ulid}")->assertOk()->viewData('page')['props'];
        $shown = array_column((array) $props['sections'], 'heading');
        $this->assertContains('Síntese da avaliação global', $shown);
        $this->assertSame([], array_values(array_filter($shown, fn ($heading): bool => str_contains((string) $heading, 'estatística do'))));

        // E um rascunho já existente também não muda de título sozinho.
        $draft = $this->reportOn($year, 'class', ['sections' => ['overall_assessment']]);
        $draftHeading = $this->asTenant(fn () => ReportSection::query()->where('report_id', $draft->id)->where('key', 'overall_assessment')->value('heading'));
        DB::table('report_sections')->where('report_id', $draft->id)->where('key', 'overall_assessment')->update(['heading' => 'Título antigo']);
        $this->as()->get("/reports/{$draft->ulid}")->assertOk();
        $this->assertSame('Título antigo', $this->asTenant(fn () => ReportSection::query()->where('report_id', $draft->id)->where('key', 'overall_assessment')->value('heading')));
        $this->assertIsString($draftHeading);
    }
}
