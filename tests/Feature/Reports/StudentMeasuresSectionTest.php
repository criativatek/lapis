<?php

namespace Tests\Feature\Reports;

use App\Domain\Reporting\SectionCatalogue;
use App\Domain\Reporting\SectionKey;
use App\Models\AcademicPeriod;
use App\Models\AssessmentAdaptationException;
use App\Models\AssessmentMomentOrigin;
use App\Models\ClassificationScope;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InterimAssessment;
use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\Report;
use App\Models\ReportSection;
use App\Models\ReportType;
use App\Models\SheetMomentKind;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Services\Assessment\Moments\AnnulAssessmentMoment;
use App\Services\Assessment\Moments\ConsolidateAssessmentMoment;
use App\Services\Reporting\ComposeReport;
use App\Services\Reporting\CreateReport;
use App\Services\Reporting\FinalizeReport;
use App\Services\Reporting\ReportNotices;
use App\Support\Usage\UsageSnapshots;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Classes\ClassAccessTestCase;

/**
 * EE21 no relatório individual — a secção opcional «Medidas: previsto, aplicação e apreciação» —
 * e a fase 1 da M5: cada relatório diz de que dia são os dados, e o formulário avisa quando o
 * período já tem um final consolidado.
 */
class StudentMeasuresSectionTest extends ClassAccessTestCase
{
    private Enrollment $student;

    private Enrollment $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        [$this->student, $this->other] = $this->asTenant(fn (): array => $this->class->enrollments()->orderBy('class_number')->take(2)->get()->all());
    }

    /**
     * @param  list<Enrollment>  $participants
     * @param  array<string, mixed>  $attributes
     */
    private function measure(array $participants, array $attributes = []): Intervention
    {
        return $this->asTenant(function () use ($participants, $attributes): Intervention {
            $measure = new Intervention;
            $measure->forceFill($attributes + [
                'class_id' => $this->class->id, 'enrollment_id' => count($participants) === 1 ? $participants[0]->id : null,
                'target_type' => count($participants) === 1 ? InterventionTargetType::Student : InterventionTargetType::Group,
                'intervention_type' => InterventionType::ExtraTime, 'evaluation_adaptation_code' => 'extra_time',
                'domain_relation' => InterventionDomainRelation::None, 'title' => 'Medida', 'description_source' => InterventionDescriptionSource::Manual,
                'status' => InterventionStatus::InProgress, 'started_on' => '2026-11-01', 'available_for_reports' => true, 'created_by' => $this->teacher->id,
            ])->save();
            $measure->participants()->sync(array_map(fn (Enrollment $enrollment): int => $enrollment->id, $participants));

            return $measure;
        });
    }

    private function exception(Intervention $measure, Enrollment $enrollment): void
    {
        $this->asTenant(function () use ($measure, $enrollment): void {
            $element = $this->class->instruments()->orderBy('id')->firstOrFail();
            $element->forceFill(['applied_on' => '2026-12-10'])->save();
            AssessmentAdaptationException::create([
                'instrument_id' => $element->id, 'enrollment_id' => $enrollment->id, 'intervention_id' => $measure->id,
                'adaptation_code' => 'extra_time', 'outcome' => 'applied_differently', 'note' => 'NOTA-DA-EXCECAO', 'created_by' => $this->teacher->id,
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function report(array $options = [], ?array $sections = ['student_identification', 'student_measures']): Report
    {
        return $this->asTenant(fn (): Report => app(CreateReport::class)->forStudent(enrollment: $this->student, author: $this->teacher, sectionKeys: $sections, options: $options));
    }

    private function section(Report $report): ReportSection
    {
        return $report->sections->firstWhere('key', 'student_measures');
    }

    #[Test]
    public function the_section_is_optional_off_by_default_and_out_of_reach_of_the_ai(): void
    {
        $this->assertFalse(SectionCatalogue::find(ReportType::Student, SectionKey::StudentMeasures)->defaultIncluded);
        $this->assertNotContains('student_measures', SectionCatalogue::rewritableKeysFor(ReportType::Student));

        $this->measure([$this->student]);
        $report = $this->report(sections: null);
        $this->assertFalse($this->section($report)->included);
        $signed = $this->asTenant(fn (): Report => app(FinalizeReport::class)->finalize($report, $this->teacher));
        $this->assertNotContains('student_measures', array_column($signed->document['sections'], 'key'));
    }

    #[Test]
    public function the_three_blocks_come_apart_with_the_fact_of_the_exception_and_the_note_only_when_asked(): void
    {
        $measure = $this->measure([$this->student]);
        $body = (string) $this->section($this->report())->body;
        $this->assertStringContainsString("\n— Registado sobre a aplicação: Sem informação registada sobre a aplicação.\n— Apreciação da eficácia: Não avaliada.", $body);

        $this->exception($measure, $this->student);
        $title = $this->asTenant(fn (): string => Instrument::query()->whereDate('applied_on', '2026-12-10')->firstOrFail()->title);
        $body = (string) $this->section($this->report())->body;
        $this->assertStringContainsString("— Registado sobre a aplicação: «{$title}», de 10/12/2026: Aplicada de outra forma.\n", $body);
        $this->assertStringNotContainsString('NOTA-DA-EXCECAO', $body);
        $this->assertStringContainsString('NOTA-DA-EXCECAO', (string) $this->section($this->report(['exception_notes' => true]))->body);
    }

    #[Test]
    public function a_measure_kept_out_of_reports_and_one_of_another_student_never_appear_and_a_group_names_nobody(): void
    {
        $this->measure([$this->student], ['available_for_reports' => false]);
        $this->measure([$this->other]);
        $this->assertNull($this->section($this->report())->body);

        $group = $this->measure([$this->student, $this->other]);
        $this->exception($group, $this->other);
        $body = (string) $this->section($this->report())->body;
        $name = $this->asTenant(fn (): string => (string) $this->other->student->identity->display_name);
        $this->assertStringContainsString('(medida de grupo; Em curso)', $body);
        $this->assertStringNotContainsString($name, $body);
        $this->assertStringContainsString('Sem informação registada sobre a aplicação.', $body, 'A exceção do colega não é deste aluno.');
    }

    #[Test]
    public function the_date_is_the_one_of_the_reading_and_a_later_section_says_so(): void
    {
        $report = $this->report();
        $notices = fn (): array => $this->asTenant(fn (): array => app(ReportNotices::class)->forDocument($report->refresh()));
        $this->assertSame(['Calculado com os dados de 15/12/2026.'], $notices());

        $before = $this->asTenant(fn (): array => UsageSnapshots::report($report->id));
        $this->travelTo(Carbon::parse('2026-12-18 10:00:00'));
        $this->asTenant(fn () => app(ComposeReport::class)->regenerate($this->section($report)));
        $this->assertSame(['Calculado com os dados de 15/12/2026, e uma secção com os de 18/12/2026.'], $notices());

        $this->asTenant(fn () => app(ComposeReport::class)->generate($report->refresh()));
        $this->assertSame(['Calculado com os dados de 18/12/2026.'], $notices());
        // Voltar a ler não é, por si, uma edição do professor.
        $after = $this->asTenant(fn (): array => UsageSnapshots::report($report->id));
        $this->assertSame($before['report']['options'] ?? null, $after['report']['options'] ?? null);
    }

    #[Test]
    public function a_report_on_an_interim_assessment_says_where_its_results_come_from(): void
    {
        $this->seedThroughTheApplication();
        $notices = $this->asTenant(function (): array {
            $interim = InterimAssessment::query()->firstOrFail();
            $report = app(CreateReport::class)->forClass(class: $this->class, author: $this->teacher, interim: $interim);

            return app(FinalizeReport::class)->finalize($report, $this->teacher)->document['notices'];
        });

        $this->assertSame(['Resultados da avaliação intercalar «Intercalar de dezembro», de 14/12/2026, tal como ficaram guardados.', 'Emitido a 15/12/2026, com os dados dessa data.'], $notices);
    }

    #[Test]
    public function the_form_is_told_of_the_consolidated_final_in_force_and_only_of_that(): void
    {
        $period = $this->asTenant(fn (): AcademicPeriod => $this->class->academicYear->periods()->where('sequence', 1)->firstOrFail());
        $read = fn (): mixed => collect($this->as($this->teacher)->getJson("/reports/contexto/{$this->class->ulid}")->assertOk()->json('periods'))->firstWhere('id', $period->id)['consolidated'];
        $this->assertNull($read());

        [, $moment] = $this->asTenant(fn (): array => app(ConsolidateAssessmentMoment::class)->captureAndConsolidate(
            $this->class, $period, ClassificationScope::Period, app(CaptureEvaluationSheet::class)->suggestedLabel($period, SheetMomentKind::Final), Carbon::parse('2026-12-15'), $this->teacher, SheetMomentKind::Final, AssessmentMomentOrigin::EvaluationSheet,
        ));
        $this->assertSame('2026-12-15', $read()['reference_date']);
        $this->assertStringEndsWith('#momento-'.$moment->ulid, $read()['href']);

        $this->asTenant(fn () => app(AnnulAssessmentMoment::class)->annul($moment, $this->teacher, 'Consolidado por engano.'));
        $this->assertNull($read());
    }
}
