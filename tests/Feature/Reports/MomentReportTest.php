<?php

namespace Tests\Feature\Reports;

use App\Models\AcademicPeriod;
use App\Models\AssessmentMoment;
use App\Models\Enrollment;
use App\Models\Report;
use App\Models\ReportScopeKind;
use App\Models\ReportStatus;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\User;
use App\Services\Assessment\BuildClassStatistics;
use App\Services\Assessment\BuildStatisticsSnapshot;
use App\Services\Assessment\CaptureInterimAssessment;
use App\Services\Assessment\Moments\CaptureMomentStatistics;
use App\Services\Assessment\Moments\CompareAssessmentMoments;
use App\Services\Reporting\Source\ClassReportSource;
use App\Services\Reporting\Source\StudentReportSource;
use App\Support\Assessment\AssessmentCutoff;
use App\Support\Hashing\CanonicalPayload;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * M5 — relatórios sobre um momento consolidado.
 *
 * O relógio fixa-se ANTES de qualquer dado (travelTo depois de criar dados é a bomba-relógio
 * conhecida deste repositório). Os momentos criam-se pelos fluxos reais (guardar a Pauta,
 * retificar, anular); só o que simula um momento antigo ou adulterado se reescreve por SQL.
 */
class MomentReportTest extends TestCase
{
    use RefreshDatabase;

    protected User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test', 'name' => 'Ana Martins']);
        $this->seed(DemoDataSeeder::class);
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }

    private function schoolClass(): SchoolClass
    {
        return $this->asTenant(fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail());
    }

    private function period(): AcademicPeriod
    {
        return $this->asTenant(fn (): AcademicPeriod => $this->schoolClass()->academicYear->periods()->where('sequence', 1)->firstOrFail());
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession(['organization_id' => $this->teacher->personalOrganization()->id]);
    }

    private function saveSheet(string $title = 'Final do 1.º Período', string $date = '2026-12-01'): AssessmentMoment
    {
        $class = $this->schoolClass();

        $this->as($this->teacher)->post("/classes/{$class->ulid}/pauta-avaliacao/{$this->period()->ulid}/guardar", [
            'moment_label' => $title,
            'effective_at' => $date,
            'scope' => 'accumulated',
        ])->assertSessionHasNoErrors()->assertRedirect();

        return $this->latestMoment();
    }

    private function latestMoment(): AssessmentMoment
    {
        return $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()->orderByDesc('id')->firstOrFail());
    }

    private function fresh(AssessmentMoment $moment): AssessmentMoment
    {
        return $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()->findOrFail($moment->id));
    }

    private function latestReport(): Report
    {
        return $this->asTenant(fn (): Report => Report::query()->latest('id')->firstOrFail());
    }

    private function reportOn(AssessmentMoment $moment, string $type = 'class', array $extra = []): Report
    {
        $this->as($this->teacher)->post('/reports', [
            'type' => $type,
            'class_id' => $this->schoolClass()->id,
            'moment' => $moment->ulid,
            ...$extra,
        ])->assertSessionHasNoErrors()->assertRedirect();

        return $this->latestReport();
    }

    /** @return array<string, mixed> */
    private function facts(Report $report): array
    {
        return $this->asTenant(fn (): array => app(ClassReportSource::class)->factsFor($report->fresh()));
    }

    /** Uma pontuação corrigida: muda a média da turma no estado de hoje. */
    private function correctAScore(): void
    {
        $this->asTenant(fn (): int => StudentItemScore::query()->where('result_state', 'assessed')->orderBy('id')->firstOrFail()->update(['points_earned' => 1]));
    }

    private function rectify(AssessmentMoment $moment): AssessmentMoment
    {
        $class = $this->schoolClass();
        $this->correctAScore();

        $this->as($this->teacher)->post("/classes/{$class->ulid}/momentos/{$moment->ulid}/retificar", ['reason' => 'Corrigi um lançamento.'])
            ->assertSessionHasNoErrors();

        return $this->latestMoment();
    }

    /** @return array<string, mixed> */
    private function showProps(Report $report): array
    {
        return $this->as($this->teacher)->get("/reports/{$report->ulid}")->assertOk()->viewData('page')['props'];
    }

    // ------------------------------------------------------ a leitura no momento

    #[Test]
    public function a_consolidated_moment_freezes_the_statistics_reading_with_an_intact_hash(): void
    {
        $moment = $this->saveSheet();

        $this->assertTrue($moment->hasStatistics());
        $this->assertTrue($moment->statisticsAreIntact());
        $this->assertSame(CanonicalPayload::hash($moment->statistics), $moment->statistics_hash);

        // O mesmo cálculo da Estatística, lido sem corte.
        $live = $this->asTenant(fn (): array => app(BuildClassStatistics::class)->for($this->schoolClass(), $this->period()));
        $this->assertEquals(json_decode((string) json_encode($live['summary']), true), $moment->statistics['summary']);
    }

    #[Test]
    public function the_reading_has_exactly_the_form_of_an_interim_photograph_and_the_interim_is_unchanged(): void
    {
        $moment = $this->saveSheet();
        $class = $this->schoolClass();
        $period = $this->period();
        $date = Carbon::parse('2026-12-01');

        $interim = $this->asTenant(fn () => app(CaptureInterimAssessment::class)->capture($class, $period, $date, $this->teacher));

        $keys = fn (array $document): array => collect(array_keys($document))->sort()->values()->all();
        $this->assertSame($keys($interim->snapshot), $keys($moment->statistics));

        // A extração do documento é a mesma que a intercalar usa: byte a byte, com o relógio parado.
        $rebuilt = $this->asTenant(function () use ($class, $period, $date): array {
            $cutoff = AssessmentCutoff::on($date);

            return app(BuildStatisticsSnapshot::class)->for($class, $period, $date, app(BuildClassStatistics::class)->for($class, $period, $cutoff), $cutoff);
        });
        $this->assertSame(CanonicalPayload::encode($interim->snapshot), CanonicalPayload::encode(json_decode((string) json_encode($rebuilt), true)));
    }

    #[Test]
    public function an_interval_moment_has_no_reading_and_a_failed_capture_gives_nothing(): void
    {
        $class = $this->schoolClass();

        $this->as($this->teacher)->post("/classes/{$class->ulid}/pauta-avaliacao/{$this->period()->ulid}/guardar", [
            'moment_label' => 'Intervalo próprio',
            'effective_at' => '2026-11-30',
            'interval_starts_on' => '2026-10-01',
            'interval_ends_on' => '2026-11-30',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $interval = $this->latestMoment();
        $this->assertNull($interval->statistics);
        $this->assertNull($interval->statistics_hash);

        // Se o motor falhar na captura, devolve-se nada — e o momento cria-se sem a leitura, nunca inventada.
        $failing = Mockery::mock(BuildClassStatistics::class);
        $failing->shouldReceive('for')->andThrow(new \RuntimeException('falhou'));

        $this->assertNull($this->asTenant(fn (): ?array => (new CaptureMomentStatistics($failing, app(BuildStatisticsSnapshot::class)))
            ->capture($class, $this->period(), Carbon::parse('2026-12-02'))));
    }

    #[Test]
    public function a_rectification_captures_the_reading_with_the_data_of_the_day(): void
    {
        $first = $this->saveSheet();
        $second = $this->rectify($first);

        $this->assertSame(2, $second->version);
        $this->assertTrue($second->statisticsAreIntact());
        $this->assertNotSame($first->statistics_hash, $second->statistics_hash);
        // A versão anterior continua com a leitura que tinha.
        $this->assertSame($first->statistics_hash, $this->fresh($first)->statistics_hash);
    }

    // --------------------------------------------------------- o relatório

    #[Test]
    public function a_historical_report_keeps_its_numbers_when_a_score_is_corrected_and_a_working_report_does_not(): void
    {
        $moment = $this->saveSheet();
        $period = $this->period();

        $historical = $this->reportOn($moment);
        $working = $this->asTenant(function () use ($period): Report {
            $this->as($this->teacher)->post('/reports', ['type' => 'class', 'class_id' => $this->schoolClass()->id, 'academic_period_id' => $period->id])->assertRedirect();

            return Report::query()->latest('id')->firstOrFail();
        });

        $this->assertSame(ReportScopeKind::Moment, $historical->scope_kind);
        $this->assertSame($moment->id, $historical->assessment_moment_id);
        $this->assertNull($historical->interim_assessment_id);

        $before = $this->facts($historical);
        $workingBefore = $this->facts($working);
        $this->assertSame('moment', $before['origin']);
        $this->assertTrue($before['available']);

        $this->correctAScore();
        $this->as($this->teacher)->post("/reports/{$historical->ulid}/gerar")->assertRedirect();

        $this->assertEquals($before['summary'], $this->facts($historical)['summary']);
        $this->assertEquals($before['students'], $this->facts($historical)['students']);
        $this->assertNotEquals($workingBefore['summary'], $this->facts($working)['summary']);
    }

    #[Test]
    public function the_numbers_agree_with_the_saved_pauta_and_with_the_comparison_of_moments(): void
    {
        $moment = $this->saveSheet();
        $report = $this->reportOn($moment);
        $facts = $this->facts($report);

        $sheet = $this->asTenant(fn () => $moment->accumulatedSheet()->firstOrFail()->payload);
        $comparison = $this->asTenant(fn (): array => app(CompareAssessmentMoments::class)->for($this->schoolClass(), [$moment->ulid]));

        // A leitura acumulada: a média da turma é a mesma, valor a valor, nas três fontes.
        $this->assertEqualsWithDelta((float) $comparison['class'][0]['mean'], (float) $facts['summary']['accumulated_average'], 0.051);

        $byEnrollment = collect($sheet['students'])->keyBy(fn (array $row) => (int) ($row['enrollment_id'] ?? 0));
        foreach ($facts['students'] as $student) {
            $row = $byEnrollment->get((int) $student['enrollment_id']);

            if ($row === null || ($row['overall']['normalized_value'] ?? null) === null || $student['accumulated_average'] === null) {
                continue;
            }

            $this->assertEqualsWithDelta((float) $row['overall']['normalized_value'], (float) $student['accumulated_average'], 0.051);
        }
    }

    #[Test]
    public function opening_a_historical_report_never_calls_the_calculation_engine(): void
    {
        $moment = $this->saveSheet();
        $student = $this->asTenant(fn (): Enrollment => Enrollment::query()->where('class_id', $this->schoolClass()->id)->orderBy('id')->firstOrFail());

        $failing = Mockery::mock(BuildClassStatistics::class);
        $failing->shouldReceive('for')->never();
        $this->app->instance(BuildClassStatistics::class, $failing);

        $report = $this->reportOn($moment);
        $this->as($this->teacher)->get("/reports/{$report->ulid}")->assertOk();
        $this->as($this->teacher)->post("/reports/{$report->ulid}/gerar")->assertRedirect();

        $studentReport = $this->reportOn($moment, 'student', ['enrollment_id' => $student->id]);
        $this->as($this->teacher)->get("/reports/{$studentReport->ulid}")->assertOk();
    }

    #[Test]
    public function an_individual_report_reads_the_students_row_kept_by_the_moment(): void
    {
        $moment = $this->saveSheet();
        $enrollment = $this->asTenant(fn (): Enrollment => Enrollment::query()->where('class_id', $this->schoolClass()->id)->orderBy('id')->firstOrFail());
        $report = $this->reportOn($moment, 'student', ['enrollment_id' => $enrollment->id]);

        $row = collect($moment->statistics['students'])->firstWhere('enrollment_id', $enrollment->id);
        $facts = $this->asTenant(fn (): array => app(StudentReportSource::class)->factsFor($report->fresh()));

        $this->assertSame('moment', $facts['origin']);
        $this->assertSame($row['name_snapshot'], $facts['student']['name']);
        $this->assertSame($row['accumulated_average'], $facts['student']['accumulated_average']);
        $this->assertArrayHasKey('primary_average', $facts['student']);
        // Registos, assiduidade e aulas lidos no dia, no intervalo do momento.
        $this->assertSame($moment->interval_starts_on->toDateString(), $facts['attendance']['from']);
        $this->assertSame($moment->reference_date->toDateString(), $facts['attendance']['to']);
    }

    #[Test]
    public function the_origin_line_names_the_moment_and_is_frozen_when_finalizing(): void
    {
        $moment = $this->saveSheet();
        $report = $this->reportOn($moment);

        $draft = $this->showProps($report)['notices'];
        $this->assertSame('Com base no momento consolidado «Final do 1.º Período», de 01/12/2026 (versão 1).', $draft[0]);
        $this->assertStringContainsString('Registos, medidas, assiduidade e aulas lidos com os dados de 15/12/2026', $draft[1]);

        $this->as($this->teacher)->post("/reports/{$report->ulid}/finalizar")->assertRedirect();

        $document = $this->latestReport()->document;
        $this->assertSame('Emitido a 15/12/2026, com base no momento consolidado «Final do 1.º Período» (versão 1).', $document['notices'][0]);
        $this->assertSame('Final do 1.º Período', $document['context']['moment']['label']);
    }

    #[Test]
    public function the_form_lists_the_moments_and_disables_those_without_a_reading(): void
    {
        $usable = $this->saveSheet('Com leitura', '2026-11-20');
        $old = $this->saveSheet('Antigo', '2026-12-01');
        DB::table('assessment_moments')->where('id', $old->id)->update(['statistics' => null, 'statistics_hash' => null]);

        $response = $this->as($this->teacher)->getJson("/reports/contexto/{$this->schoolClass()->ulid}")->assertOk()->json();

        $this->assertSame(['Com leitura', 'Antigo'], array_column($response['moments'], 'label'));
        $this->assertTrue($response['moments'][0]['usable']);
        $this->assertFalse($response['moments'][1]['usable']);
        $this->assertSame('Sem leitura estatística guardada: consolidado antes desta versão.', $response['moments'][1]['unavailable']);
        $this->assertSame($usable->version, $response['moments'][0]['version']);

        // E não se cria um relatório sobre ele.
        $this->as($this->teacher)->post('/reports', ['type' => 'class', 'class_id' => $this->schoolClass()->id, 'moment' => $old->ulid])
            ->assertSessionHasErrors('moment');
    }

    #[Test]
    public function the_consolidated_notice_offers_the_moment_only_when_it_has_a_reading(): void
    {
        $moment = $this->saveSheet('Final do 1.º Período', '2026-12-01');
        DB::table('assessment_moments')->where('id', $moment->id)->update(['kind' => 'period_final']);
        $periodId = $this->period()->id;

        $with = $this->as($this->teacher)->getJson("/reports/contexto/{$this->schoolClass()->ulid}")->json('periods');
        $this->assertSame($moment->ulid, collect($with)->firstWhere('id', $periodId)['consolidated']['moment']);

        DB::table('assessment_moments')->where('id', $moment->id)->update(['statistics' => null, 'statistics_hash' => null]);
        $without = $this->as($this->teacher)->getJson("/reports/contexto/{$this->schoolClass()->ulid}")->json('periods');
        $this->assertNull(collect($without)->firstWhere('id', $periodId)['consolidated']['moment']);
    }

    #[Test]
    public function an_interim_moment_opens_the_existing_interim_report(): void
    {
        $class = $this->schoolClass();
        $this->as($this->teacher)->post("/classes/{$class->ulid}/avaliacoes-intercalares", [
            'academic_period_id' => $this->period()->id, 'reference_date' => '2026-11-20', 'name' => 'Intercalar de novembro',
        ])->assertSessionHasNoErrors();
        $moment = $this->latestMoment();
        $this->assertTrue($moment->isInterim());
        $this->assertNull($moment->statistics);

        $this->as($this->teacher)->post('/reports', ['type' => 'class', 'class_id' => $class->id, 'moment' => $moment->ulid])->assertRedirect();
        $report = $this->latestReport();

        $this->assertSame(ReportScopeKind::Interim, $report->scope_kind);
        $this->assertSame($moment->interim_assessment_id, $report->interim_assessment_id);
        $this->assertNull($report->assessment_moment_id);

        // Abre e finaliza como sempre.
        $this->as($this->teacher)->post("/reports/{$report->ulid}/finalizar")->assertRedirect();
        $this->assertSame(ReportStatus::Finalized, $this->latestReport()->status);
        $this->assertNull($this->latestReport()->document['context']['moment']);
    }

    #[Test]
    public function a_corrupted_reading_blocks_creating_and_finalizing(): void
    {
        $moment = $this->saveSheet();
        $report = $this->reportOn($moment);

        // Adulterado sem selar de novo.
        $tampered = $moment->statistics;
        $tampered['summary']['students_total'] = 999;
        DB::table('assessment_moments')->where('id', $moment->id)->update(['statistics' => json_encode($tampered)]);

        $this->as($this->teacher)->post('/reports', ['type' => 'class', 'class_id' => $this->schoolClass()->id, 'moment' => $moment->ulid])
            ->assertSessionHasErrors('moment');

        // O rascunho que já existia abre, sem usar a leitura, e não finaliza.
        $this->assertFalse($this->facts($report)['available']);
        $this->as($this->teacher)->get("/reports/{$report->ulid}")->assertOk();
        $this->as($this->teacher)->post("/reports/{$report->ulid}/finalizar");
        $this->assertSame(ReportStatus::Draft, $this->latestReport()->status);
    }

    #[Test]
    public function a_student_who_is_not_in_the_moment_has_no_historical_report(): void
    {
        $moment = $this->saveSheet();
        $enrollment = $this->asTenant(fn (): Enrollment => Enrollment::query()->where('class_id', $this->schoolClass()->id)->orderBy('id')->firstOrFail());

        $reading = $moment->statistics;
        $reading['students'] = array_values(array_filter($reading['students'], fn (array $row): bool => (int) $row['enrollment_id'] !== (int) $enrollment->id));
        DB::table('assessment_moments')->where('id', $moment->id)->update(['statistics' => json_encode($reading), 'statistics_hash' => CanonicalPayload::hash($reading)]);

        $this->as($this->teacher)->post('/reports', ['type' => 'student', 'class_id' => $this->schoolClass()->id, 'enrollment_id' => $enrollment->id, 'moment' => $moment->ulid])
            ->assertSessionHasErrors('moment');
    }

    // ------------------------------------------------ retificação e anulação

    #[Test]
    public function a_draft_on_a_rectified_version_warns_and_keeps_it_until_the_teacher_updates(): void
    {
        $first = $this->saveSheet();
        $report = $this->reportOn($first);
        $section = $this->asTenant(fn () => $report->sections()->orderBy('id')->firstOrFail());
        $this->asTenant(fn () => $section->update(['body' => 'Texto escrito pelo professor.', 'edited' => true]));

        $second = $this->rectify($first);

        $state = $this->showProps($report)['momentState'];
        $this->assertSame('superseded', $state['kind']);
        $this->assertTrue($state['can_update']);
        $this->assertSame('Corrigi um lançamento.', $state['reason']);
        $this->assertStringContainsString('Este relatório usa a versão 1.', $state['message']);
        $this->assertSame($first->id, $this->latestReport()->assessment_moment_id);
        $this->assertEquals($first->statistics['summary'], $this->facts($report)['summary']);

        $this->as($this->teacher)->post("/reports/{$report->ulid}/momento")->assertRedirect();

        $updated = $this->latestReport();
        $this->assertSame($second->id, $updated->assessment_moment_id);
        $this->assertStringContainsString('versão 2', $updated->scope_label);
        $this->assertNull($this->showProps($report)['momentState']);
        $this->assertSame('Texto escrito pelo professor.', $this->asTenant(fn () => $section->fresh()->body));
        $this->assertEquals($second->statistics['summary'], $this->facts($updated)['summary']);
    }

    #[Test]
    public function a_draft_on_a_rectified_version_still_finalizes_and_stays_on_that_version(): void
    {
        // Fixa o comportamento atual, decidido: o rascunho sobre a versão substituída finaliza,
        // com o aviso, e não muda sozinho de momento.
        $first = $this->saveSheet();
        $report = $this->reportOn($first);
        $this->rectify($first);

        $this->assertSame('superseded', $this->showProps($report)['momentState']['kind']);

        $this->as($this->teacher)->post("/reports/{$report->ulid}/finalizar")->assertSessionHasNoErrors()->assertRedirect();

        $finalized = $this->latestReport();
        $this->assertSame(ReportStatus::Finalized, $finalized->status);
        $this->assertSame($first->id, $finalized->assessment_moment_id);
        $this->assertNotNull($finalized->document_hash);
    }

    #[Test]
    public function a_draft_on_an_annulled_moment_warns_and_does_not_finalize(): void
    {
        $moment = $this->saveSheet();
        $report = $this->reportOn($moment);

        $this->as($this->teacher)->post("/classes/{$this->schoolClass()->ulid}/momentos/{$moment->ulid}/anular", ['reason' => 'Guardado por engano, anulo.'])
            ->assertSessionHasNoErrors();

        $state = $this->showProps($report)['momentState'];
        $this->assertSame('annulled', $state['kind']);
        $this->assertTrue($state['blocks_finalizing']);
        $this->assertSame('Guardado por engano, anulo.', $state['reason']);

        $this->as($this->teacher)->post("/reports/{$report->ulid}/finalizar");
        $this->assertSame(ReportStatus::Draft, $this->latestReport()->status);
        $this->as($this->teacher)->post("/reports/{$report->ulid}/momento");
        $this->assertSame($moment->id, $this->latestReport()->assessment_moment_id);
    }

    #[Test]
    public function a_finalized_report_is_never_reissued_and_the_note_lives_only_on_the_screen(): void
    {
        $first = $this->saveSheet();
        $report = $this->reportOn($first);
        $this->as($this->teacher)->post("/reports/{$report->ulid}/finalizar")->assertRedirect();
        $hash = $this->latestReport()->document_hash;

        $second = $this->rectify($first);

        $props = $this->showProps($report);
        $this->assertSame('superseded', $props['momentState']['kind']);
        $this->assertTrue($props['momentState']['can_derive']);
        $this->assertStringContainsString('entretanto retificada', $props['momentState']['message']);
        $this->assertStringNotContainsString('retificada', implode(' ', $props['notices']));
        $this->assertStringNotContainsString('retificada', (string) json_encode($this->latestReport()->document));
        $this->assertSame($hash, $this->latestReport()->document_hash);

        // «Criar relatório sobre a versão em vigor», pela derivação que já existe.
        $this->as($this->teacher)->post("/reports/{$report->ulid}/derivar", ['moment' => $second->ulid])->assertSessionHasNoErrors()->assertRedirect();
        $derived = $this->latestReport();
        $this->assertSame(ReportStatus::Draft, $derived->status);
        $this->assertSame($second->id, $derived->assessment_moment_id);
        $this->assertSame($report->id, $derived->based_on_report_id);
        $this->assertSame(ReportScopeKind::Moment, $derived->scope_kind);
    }

    #[Test]
    public function an_old_interim_report_opens_and_finalizes_as_before(): void
    {
        $class = $this->schoolClass();
        $interim = $this->asTenant(fn () => app(CaptureInterimAssessment::class)->capture($class, $this->period(), Carbon::parse('2026-11-20'), $this->teacher));

        $this->as($this->teacher)->post('/reports', ['type' => 'class', 'class_id' => $class->id, 'interim_assessment_id' => $interim->id])->assertRedirect();
        $report = $this->latestReport();

        $props = $this->showProps($report);
        $this->assertNull($props['momentState']);
        $this->assertStringContainsString('Resultados da avaliação intercalar', $props['notices'][0]);
        $this->assertSame('interim_snapshot', $this->facts($report)['origin']);

        $this->as($this->teacher)->post("/reports/{$report->ulid}/finalizar")->assertRedirect();
        $this->assertSame(ReportStatus::Finalized, $this->latestReport()->status);
    }
}
