<?php

namespace Tests\Feature\Assessment\Moments;

use App\Models\AcademicPeriod;
use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentKind;
use App\Models\AssessmentMomentOrigin;
use App\Models\AssessmentMomentStatus;
use App\Models\AuditEvent;
use App\Models\ClassificationScope;
use App\Models\EvaluationSheetExport;
use App\Models\InterimAssessment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\SheetMomentKind;
use App\Models\User;
use App\Services\Assessment\Advanced\BuildAssessmentTimeline;
use App\Services\Assessment\BuildClassSynopsis;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Services\Assessment\CaptureInterimAssessment;
use App\Services\Assessment\Moments\AnnulAssessmentMoment;
use App\Services\Assessment\Moments\ConvertLegacyAssessmentRecords;
use App\Services\Assessment\Moments\SuggestFormalMoments;
use App\Support\Hashing\CanonicalPayload;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;

/**
 * Integrar no histórico consolidado o que foi guardado antes dele (E08, conclusão; issue #199,
 * ponto 9): um momento convertido é SÓ um cabeçalho que aponta para o conteúdo que já existe.
 *
 * Os registos «antigos» fazem-se com os serviços de captura, que não criam momento nenhum. O
 * relógio fixa-se ANTES de qualquer dado.
 */
class ConvertLegacyAssessmentRecordsTest extends TestCase
{
    use RefreshDatabase;
    use SubscribesOrganizations;

    protected User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        // O relógio ANTES de qualquer dado: os dados nascem na data do teste,
        // seja qual for o dia em que a suite corre.
        $this->travelTo(Carbon::parse('2026-12-07 09:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test', 'name' => 'Ana Martins']);
        $this->seed(DemoDataSeeder::class);
        $this->subscribeOrganizationTo($this->teacher->personalOrganization(), 'pro');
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

    /** @return array{SchoolClass, AcademicPeriod} */
    private function context(): array
    {
        return $this->asTenant(function (): array {
            $schoolClass = SchoolClass::where('label', '7.º A')->firstOrFail();

            return [$schoolClass, $schoolClass->academicYear->periods()->where('sequence', 1)->firstOrFail()];
        });
    }

    private function structuralFinalTitle(): string
    {
        [, $period] = $this->context();

        return app(CaptureEvaluationSheet::class)->suggestedLabel($period, SheetMomentKind::Final);
    }

    /** Uma Pauta guardada antes da consolidação: capturada sem cabeçalho nenhum. */
    private function legacySheet(
        ClassificationScope $scope = ClassificationScope::Period,
        ?string $label = null,
        SheetMomentKind $moment = SheetMomentKind::Final,
        ?User $author = null,
    ): EvaluationSheetExport {
        [$class, $period] = $this->context();

        return $this->asTenant(fn (): EvaluationSheetExport => app(CaptureEvaluationSheet::class)->capture(
            $class,
            $period,
            $scope,
            $label ?? $this->structuralFinalTitle(),
            Carbon::parse($period->starts_on->copy()->addDays(30)->toDateString()),
            $author ?? $this->teacher,
            moment: $moment,
        ));
    }

    private function legacyInterim(string $name = 'Intercalar de novembro', string $date = '2026-11-15'): InterimAssessment
    {
        [$class, $period] = $this->context();

        return $this->asTenant(fn (): InterimAssessment => app(CaptureInterimAssessment::class)
            ->capture($class, $period, Carbon::parse($date), $this->teacher, ['name' => $name]));
    }

    /** Um registo cujo payload é o de uma versão antiga: não diz qual dos dois momentos era. */
    private function withoutMomentKind(EvaluationSheetExport $sheet): EvaluationSheetExport
    {
        $payload = $sheet->payload;
        unset($payload['moment']['kind']);
        $payload['version'] = 1;

        DB::table('evaluation_sheet_exports')->where('id', $sheet->id)->update([
            'payload' => json_encode($payload),
            'payload_hash' => CanonicalPayload::hash($payload),
        ]);

        return $this->asTenant(fn (): EvaluationSheetExport => EvaluationSheetExport::query()->findOrFail($sheet->id));
    }

    /** @return Builder<AuditEvent> */
    private function events(): Builder
    {
        return AuditEvent::withoutGlobalScopes();
    }

    private function act(): static
    {
        return $this->actingAs($this->teacher)->withSession(['organization_id' => $this->teacher->personalOrganization()->id]);
    }

    /** @return array<string, mixed> */
    private function convert(bool $dryRun = false, ?string $classUlid = null, ?Organization $organization = null): array
    {
        return app(ConvertLegacyAssessmentRecords::class)
            ->convertOrganization($organization ?? $this->teacher->personalOrganization(), $classUlid, $dryRun);
    }

    /** @return list<AssessmentMoment> */
    private function moments(): array
    {
        return $this->asTenant(fn (): array => AssessmentMoment::query()->orderBy('id')->get()->all());
    }

    private function momentOf(EvaluationSheetExport|InterimAssessment $record): AssessmentMoment
    {
        return $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()
            ->where($record instanceof InterimAssessment ? 'interim_assessment_id' : 'period_sheet_id', $record->id)
            ->when(
                $record instanceof EvaluationSheetExport && $record->scope === ClassificationScope::Accumulated,
                fn ($query) => $query->orWhere('accumulated_sheet_id', $record->id),
            )
            ->firstOrFail());
    }

    /** @return array<string, mixed> */
    private function historyProps(): array
    {
        [$class] = $this->context();
        $response = $this->act()->get("/classes/{$class->ulid}/pauta-avaliacao/historico");
        $response->assertOk();

        return $response->viewData('page')['props'];
    }

    // ------------------------------------------------------------- a conversão

    #[Test]
    public function an_interim_assessment_becomes_an_interim_moment_pointing_at_the_photograph_untouched(): void
    {
        $interim = $this->legacyInterim();
        $rawBefore = DB::table('interim_assessments')->where('id', $interim->id)->first();

        $this->travelTo(Carbon::parse('2026-12-21 18:30:00'));
        $counts = $this->convert();

        $this->assertSame(1, $counts['converted_total']);
        $this->assertSame(1, $counts['converted']['interim']);

        $moment = $this->momentOf($interim);
        $this->assertSame(AssessmentMomentKind::Interim, $moment->kind);
        $this->assertSame(AssessmentMomentOrigin::LegacyConversion, $moment->origin);
        $this->assertTrue($moment->isLegacy());
        $this->assertSame(AssessmentMomentStatus::Valid, $moment->status);
        $this->assertSame(1, $moment->version);
        $this->assertNull($moment->period_sheet_id);
        $this->assertNull($moment->accumulated_sheet_id);
        $this->assertSame('Intercalar de novembro', $moment->label);
        $this->assertSame('2026-11-15', $moment->reference_date->toDateString());
        // O autor e o instante ORIGINAIS do registo, nunca de quem corre a conversão.
        $this->assertSame($this->teacher->id, $moment->confirmed_by);
        $this->assertSame('2026-12-07 09:00:00', $moment->confirmed_at->format('Y-m-d H:i:s'));

        // Nem um byte da fotografia mudou.
        $this->assertEquals($rawBefore, DB::table('interim_assessments')->where('id', $interim->id)->first());
        $this->assertTrue($interim->fresh()->isIntact());
    }

    #[Test]
    public function a_period_sheet_becomes_a_moment_with_only_the_period_reading(): void
    {
        $sheet = $this->legacySheet();
        $rawBefore = DB::table('evaluation_sheet_exports')->where('id', $sheet->id)->first();

        $this->convert();

        $moment = $this->momentOf($sheet);
        $this->assertSame($sheet->id, $moment->period_sheet_id);
        $this->assertNull($moment->accumulated_sheet_id);
        $this->assertNull($moment->interim_assessment_id);
        $this->assertSame($sheet->moment_label, $moment->label);
        $this->assertSame($sheet->effective_at->toDateString(), $moment->reference_date->toDateString());
        $this->assertSame('2026-12-07 09:00:00', $moment->confirmed_at->format('Y-m-d H:i:s'));
        $this->assertSame($this->teacher->id, $moment->confirmed_by);
        $this->assertEquals($rawBefore, DB::table('evaluation_sheet_exports')->where('id', $sheet->id)->first());
        $this->assertSame(1, $this->asTenant(fn (): int => EvaluationSheetExport::query()->count()), 'nada se captura de novo');
    }

    #[Test]
    public function an_accumulated_sheet_becomes_a_moment_with_only_the_accumulated_reading(): void
    {
        $sheet = $this->legacySheet(ClassificationScope::Accumulated);

        $this->convert();

        $moment = $this->momentOf($sheet);
        $this->assertNull($moment->period_sheet_id);
        $this->assertSame($sheet->id, $moment->accumulated_sheet_id);
        $this->assertNull($moment->interim_assessment_id);
    }

    #[Test]
    public function the_kind_is_decided_only_from_what_the_record_says(): void
    {
        $structural = $this->legacySheet();
        $this->travelTo(Carbon::parse('2026-12-08 09:00:00'));
        $other = $this->legacySheet(label: 'Revisão de dezembro');
        $this->travelTo(Carbon::parse('2026-12-09 09:00:00'));
        $interimTab = $this->legacySheet(label: 'Intercalar 1.º Semestre', moment: SheetMomentKind::Interim);
        $this->travelTo(Carbon::parse('2026-12-10 09:00:00'));
        $v1 = $this->withoutMomentKind($this->legacySheet(label: $this->structuralFinalTitle()));

        $this->convert();

        $this->assertSame(AssessmentMomentKind::Custom, $this->momentOf($v1)->kind, 'um payload que não diz o momento é personalizado');
        $this->assertSame(AssessmentMomentKind::Custom, $this->momentOf($other)->kind, 'final com outro título é personalizado');
        $this->assertSame(AssessmentMomentKind::Interim, $this->momentOf($interimTab)->kind);
        // O título estrutural do final, e só ele (e o mais recente dos dois com esse título é o v1, personalizado).
        $this->assertSame(AssessmentMomentKind::PeriodFinal, $this->momentOf($structural)->kind);

        foreach ($this->moments() as $moment) {
            $this->assertNotSame(AssessmentMomentKind::YearFinal, $moment->kind);
        }
    }

    #[Test]
    public function the_structural_title_is_judged_against_the_frozen_period_label_not_the_live_one(): void
    {
        $sheet = $this->legacySheet();
        [, $period] = $this->context();
        // O período foi renomeado depois de a pauta ser guardada.
        $this->asTenant(fn () => AcademicPeriod::query()->whereKey($period->id)->update(['label' => 'Primeiro Semestre']));

        $this->convert();

        $this->assertSame(AssessmentMomentKind::PeriodFinal, $this->momentOf($sheet)->kind);
    }

    #[Test]
    public function the_kind_comes_only_from_the_record_so_several_records_of_a_unit_all_keep_it(): void
    {
        $older = $this->legacySheet();
        $this->travelTo(Carbon::parse('2026-12-11 09:00:00'));
        $newer = $this->legacySheet();
        $this->travelTo(Carbon::parse('2026-12-09 09:00:00'));
        $olderInterim = $this->legacyInterim('Intercalar antiga', '2026-10-15');
        $this->travelTo(Carbon::parse('2026-12-12 09:00:00'));
        $newerInterim = $this->legacyInterim('Intercalar nova', '2026-11-15');

        $counts = $this->convert();

        // Nenhum é despromovido por causa de outro: uma intercalar é sempre intercalar.
        $this->assertSame(AssessmentMomentKind::PeriodFinal, $this->momentOf($older)->kind);
        $this->assertSame(AssessmentMomentKind::PeriodFinal, $this->momentOf($newer)->kind);
        $this->assertSame(AssessmentMomentKind::Interim, $this->momentOf($olderInterim)->kind);
        $this->assertSame(AssessmentMomentKind::Interim, $this->momentOf($newerInterim)->kind);
        $this->assertSame(['interim' => 2, 'period_final' => 2, 'custom' => 0], $counts['converted']);
        $this->assertArrayNotHasKey('formal_kind_not_assigned', $this->momentOf($older)->basis['derivation']);

        // E o que lê «tipo:período» fica com o mais recente de cada tipo.
        [$class] = $this->context();
        $items = collect($this->asTenant(fn (): array => app(SuggestFormalMoments::class)->for($class, now())));
        $this->assertSame($this->momentOf($newer)->ulid, $items->first(fn (array $item): bool => $item['type'] === 'period_final' && $item['moment_ulid'] !== null)['moment_ulid']);
        $this->assertSame($this->momentOf($newerInterim)->ulid, $items->first(fn (array $item): bool => $item['type'] === 'interim' && $item['moment_ulid'] !== null)['moment_ulid']);
    }

    #[Test]
    public function saving_the_sheet_next_to_a_converted_final_creates_the_native_moment(): void
    {
        $old = $this->legacySheet();
        $this->convert();
        $this->travelTo(Carbon::parse('2026-12-14 09:00:00'));
        [$class, $period] = $this->context();

        // Só há um convertido: é história, e guardar cria o momento nativo (sem recusa).
        $this->act()->post("/classes/{$class->ulid}/pauta-avaliacao/{$period->ulid}/guardar", [
            'moment_label' => $this->structuralFinalTitle(),
            'effective_at' => $period->starts_on->copy()->addDays(40)->toDateString(),
            'scope' => 'period',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(AssessmentMomentKind::PeriodFinal, $this->momentOf($old)->kind);
        $this->assertSame(2, $this->asTenant(fn (): int => AssessmentMoment::query()->where('kind', 'period_final')->count()));
        $this->assertSame(1, $this->asTenant(fn (): int => AssessmentMoment::query()->where('kind', 'period_final')->where('origin', 'evaluation_sheet')->count()));
    }

    #[Test]
    public function the_basis_is_honest_and_never_borrows_todays_profile(): void
    {
        $sheet = $this->legacySheet();
        $this->convert();

        $moment = $this->momentOf($sheet);
        $basis = $moment->basis;

        $this->assertTrue($basis['legacy']);
        $this->assertNull($basis['profile']);
        $this->assertNull($moment->assessment_profile_version_id);
        $this->assertContains('profile_and_rules', $basis['unrecorded']);
        $this->assertContains('accumulated_reading', $basis['unrecorded']);
        $this->assertContains('interval', $basis['unrecorded']);
        $this->assertSame('current_period_dates', $basis['derivation']['interval']);
        $this->assertSame($sheet->ulid, $basis['content']['period_sheet']['ulid']);
        $this->assertSame($sheet->payload_hash, $basis['content']['period_sheet']['payload_hash']);
        $this->assertArrayNotHasKey('accumulated_sheet', $basis['content']);
        $this->assertSame(CanonicalPayload::hash($basis), $moment->basis_hash);
        $this->assertArrayNotHasKey('rectification', $basis);
    }

    #[Test]
    public function the_reference_date_falls_back_to_the_day_it_was_saved_and_says_so(): void
    {
        $sheet = $this->legacySheet();
        DB::table('evaluation_sheet_exports')->where('id', $sheet->id)->update(['effective_at' => null]);

        $this->convert();

        $moment = $this->momentOf($sheet);
        $this->assertSame('2026-12-07', $moment->reference_date->toDateString());
        $this->assertSame('saved_at', $moment->basis['derivation']['reference_date']);
    }

    #[Test]
    public function the_original_author_is_kept_even_when_there_is_none(): void
    {
        $sheet = $this->legacySheet();
        DB::table('evaluation_sheet_exports')->where('id', $sheet->id)->update(['exported_by' => null]);
        $this->travelTo(Carbon::parse('2026-12-08 09:00:00'));
        $other = $this->legacySheet(label: 'Outra pauta');

        $this->actingAs(User::factory()->create());
        $this->convert();

        $this->assertNull($this->momentOf($sheet)->confirmed_by, 'nunca quem corre a conversão');
        $this->assertSame($this->teacher->id, $this->momentOf($other)->confirmed_by);
    }

    #[Test]
    public function content_that_fails_its_integrity_check_is_not_converted_and_is_counted(): void
    {
        $tampered = $this->legacySheet();
        $payload = $tampered->payload;
        $payload['class']['label'] = 'Adulterada';
        DB::table('evaluation_sheet_exports')->where('id', $tampered->id)->update(['payload' => json_encode($payload)]);

        $interim = $this->legacyInterim();
        $snapshot = $interim->snapshot;
        $snapshot['class']['label'] = 'Adulterada';
        DB::table('interim_assessments')->where('id', $interim->id)->update(['snapshot' => json_encode($snapshot)]);

        $counts = $this->convert();

        $this->assertSame(0, $counts['converted_total']);
        $this->assertSame(2, $counts['without_integrity']);
        $this->assertSame([], $this->moments());
    }

    #[Test]
    public function something_that_already_belongs_to_a_moment_is_never_converted_again_in_any_state(): void
    {
        [$class, $period] = $this->context();
        $this->act()->post("/classes/{$class->ulid}/pauta-avaliacao/{$period->ulid}/guardar", [
            'moment_label' => 'Revisão', 'effective_at' => $period->starts_on->copy()->addDays(30)->toDateString(), 'scope' => 'period',
        ])->assertRedirect();
        // Anula-se: continua a ser dono das suas duas pautas.
        $native = $this->moments()[0];
        $this->asTenant(fn () => app(AnnulAssessmentMoment::class)->annul($native, $this->teacher, 'Guardado por engano.'));

        $counts = $this->convert();

        $this->assertSame(0, $counts['converted_total']);
        $this->assertCount(1, $this->moments());
    }

    #[Test]
    public function running_it_twice_creates_nothing_the_second_time(): void
    {
        $this->legacySheet();
        $this->legacyInterim();
        $this->legacySheet(ClassificationScope::Accumulated, 'Acumulada antiga');

        $first = $this->convert();
        $moments = $this->moments();
        $second = $this->convert();

        $this->assertSame(3, $first['converted_total']);
        $this->assertSame(0, $second['converted_total']);
        $this->assertSame(3, $second['already_converted']);
        $this->assertEquals(array_map(fn (AssessmentMoment $moment): int => $moment->id, $moments), array_map(fn (AssessmentMoment $moment): int => $moment->id, $this->moments()));
        $this->assertSame(1, $this->events()->where('event', 'assessment_moments.legacy_converted')->count());
    }

    #[Test]
    public function a_dry_run_counts_and_writes_nothing(): void
    {
        $this->legacySheet();
        $this->legacyInterim();

        $counts = $this->convert(dryRun: true);

        $this->assertSame(2, $counts['converted_total']);
        $this->assertSame([], $this->moments());
        $this->assertSame(0, $this->events()->where('event', 'assessment_moments.legacy_converted')->count());
    }

    #[Test]
    public function the_class_filter_and_the_organization_isolation_are_respected(): void
    {
        $sheet = $this->legacySheet();
        $stranger = User::factory()->create();

        // Outra organização: não vê nem toca nos registos desta.
        $this->assertSame(0, $this->convert(organization: $stranger->personalOrganization())['converted_total']);
        $this->assertSame([], $this->moments());

        // Outra turma (um ulid que não é desta organização): o filtro deixa esta de fora.
        $this->assertSame(0, $this->convert(classUlid: (string) Str::ulid())['converted_total']);
        $this->assertSame([], $this->moments());

        [$class] = $this->context();
        $this->assertSame(1, $this->convert(classUlid: $class->ulid)['converted_total']);
        $this->assertSame($sheet->id, $this->moments()[0]->period_sheet_id);
    }

    #[Test]
    public function an_interval_reading_is_never_converted(): void
    {
        $sheet = $this->legacySheet();
        DB::table('evaluation_sheet_exports')->where('id', $sheet->id)->update(['interval_starts_on' => '2026-11-01', 'interval_ends_on' => '2026-11-30']);

        $counts = $this->convert();

        $this->assertSame(0, $counts['converted_total']);
        $this->assertSame(1, $counts['ignored']);
    }

    #[Test]
    public function the_command_reports_counts_only_and_audits_once_per_organization_without_a_causer(): void
    {
        $this->legacySheet();
        $this->legacyInterim();

        $this->artisan('lapis:assessment-moments:convert-legacy', ['--dry-run' => true])
            ->expectsOutputToContain('simulação')
            ->assertSuccessful();
        $this->assertSame([], $this->moments());

        Artisan::call('lapis:assessment-moments:convert-legacy', ['--organization' => $this->teacher->personalOrganization()->id]);
        $output = Artisan::output();

        $this->assertStringContainsString('convertidos 2', $output);
        $this->assertStringContainsString('interim: 1', $output);
        $this->assertStringNotContainsString('Ana', $output);
        $this->assertCount(2, $this->moments());

        $events = $this->events()->where('event', 'assessment_moments.legacy_converted')->get();
        $this->assertCount(1, $events);
        $this->assertNull($events[0]->causer_id);
        $this->assertSame(2, $events[0]->properties['converted_total']);
        // Sem auditoria por registo.
        $this->assertSame(0, $this->events()->where('event', 'like', 'assessment_moment.%')->count());

        $this->artisan('lapis:assessment-moments:convert-legacy', ['--organization' => 999999])->assertFailed();
    }

    // ------------------------------------------- o resto do produto lê-os bem

    #[Test]
    public function the_reads_in_force_give_the_same_result_before_and_after_converting(): void
    {
        [$class] = $this->context();
        $this->legacySheet();
        $this->travelTo(Carbon::parse('2026-12-08 09:00:00'));
        $this->legacySheet(label: 'Intercalar 1.º Semestre', moment: SheetMomentKind::Interim);
        $this->travelTo(Carbon::parse('2026-12-09 09:00:00'));
        $this->legacySheet(ClassificationScope::Accumulated, 'Só acumulada');
        $this->legacyInterim();

        $read = fn (): array => $this->asTenant(fn (): array => [
            'timeline' => json_decode((string) json_encode(app(BuildAssessmentTimeline::class)->for($class)), true),
            'synopsis' => json_decode((string) json_encode(app(BuildClassSynopsis::class)->for($class)), true),
            'interims' => InterimAssessment::query()->inForce()->pluck('id')->all(),
            'sheets' => EvaluationSheetExport::query()->inForce()->pluck('id')->all(),
        ]);

        $before = $read();
        $this->convert();
        $after = $read();

        $this->assertCount(4, $this->moments());
        $this->assertEquals($before, $after);
        // A leitura acumulada isolada continua a avisar que não é um ponto da linha dos momentos.
        $this->assertContains('moment_not_standalone', array_column($after['timeline']['notices'] ?? [], 'code'));
    }

    #[Test]
    public function the_history_lists_the_converted_moments_with_one_reading_and_keeps_the_rest_as_original_records(): void
    {
        $sheet = $this->legacySheet();
        $this->travelTo(Carbon::parse('2026-12-08 09:00:00'));
        $tampered = $this->legacySheet(label: 'Adulterada');
        DB::table('evaluation_sheet_exports')->where('id', $tampered->id)->update(['payload' => json_encode(['x' => 1])]);
        $interim = $this->legacyInterim();
        $this->convert();

        $props = $this->historyProps();

        $this->assertCount(2, $props['moments']);
        $byTitle = collect($props['moments'])->keyBy(fn (array $chain): string => $chain['versions'][0]['title']);

        $sheetVersion = $byTitle[$sheet->moment_label]['versions'][0];
        $this->assertTrue($sheetVersion['is_legacy']);
        $this->assertSame('Histórico anterior à consolidação', $sheetVersion['origin_label']);
        $this->assertCount(1, $sheetVersion['readings']);
        $this->assertSame('period', $sheetVersion['readings'][0]['scope']);
        $this->assertStringContainsString('só existe a leitura do período', $sheetVersion['legacy_note']);
        $this->assertStringContainsString('os critérios da altura não ficaram registados', $sheetVersion['legacy_note']);

        $interimVersion = $byTitle[$interim->name]['versions'][0];
        $this->assertTrue($interimVersion['is_legacy']);
        $this->assertNull($interimVersion['readings']);
        $this->assertSame($interim->ulid, $interimVersion['interim']['ulid']);

        // O que não se converteu continua solto, como registo original.
        $this->assertCount(1, $props['entries']);
        $this->assertSame($tampered->ulid, $props['entries'][0]['ulid']);
    }

    #[Test]
    public function the_banners_say_the_same_and_do_not_break_without_the_other_reading(): void
    {
        [$class] = $this->context();
        $sheet = $this->legacySheet();
        $interim = $this->legacyInterim();
        $this->convert();

        $page = $this->act()->get("/classes/{$class->ulid}/pauta-avaliacao/historico/{$sheet->ulid}");
        $page->assertOk();
        $banner = $page->viewData('page')['props']['moment'];
        $this->assertTrue($banner['is_legacy']);
        $this->assertNull($banner['other_reading']);
        $this->assertSame('Leitura circunscrita ao período', $banner['reading_label']);

        $page = $this->act()->get("/classes/{$class->ulid}/avaliacoes-intercalares/{$interim->ulid}");
        $page->assertOk();
        $this->assertTrue($page->viewData('page')['props']['moment']['is_legacy']);
        $this->assertStringContainsString('só existe a fotografia da altura', $page->viewData('page')['props']['moment']['legacy_note']);
    }

    #[Test]
    public function a_converted_interim_assessment_cannot_be_deleted_only_annulled(): void
    {
        [$class] = $this->context();
        $interim = $this->legacyInterim();
        $this->convert();

        $this->act()
            ->delete("/classes/{$class->ulid}/avaliacoes-intercalares/{$interim->ulid}")
            ->assertSessionHasErrors('delete');

        $this->assertSame(1, $this->asTenant(fn (): int => InterimAssessment::query()->count()));
    }

    #[Test]
    public function rectifying_a_converted_sheet_creates_a_native_version_with_both_readings_and_keeps_the_original(): void
    {
        [$class] = $this->context();
        $sheet = $this->legacySheet();
        $this->convert();
        $original = $this->momentOf($sheet);

        $this->travelTo(Carbon::parse('2026-12-16 10:00:00'));
        $this->act()
            ->post("/classes/{$class->ulid}/momentos/{$original->ulid}/retificar", ['reason' => 'Passa a ter as duas leituras.'])
            ->assertSessionHasNoErrors();

        $this->asTenant(function () use ($original): void {
            $old = AssessmentMoment::query()->findOrFail($original->id);
            $new = AssessmentMoment::query()->where('rectifies_id', $original->id)->firstOrFail();

            $this->assertSame(AssessmentMomentStatus::Superseded, $old->status);
            $this->assertSame(AssessmentMomentOrigin::LegacyConversion, $old->origin, 'a versão original fica como estava');
            $this->assertSame(AssessmentMomentOrigin::EvaluationSheet, $new->origin);
            $this->assertNotNull($new->period_sheet_id);
            $this->assertNotNull($new->accumulated_sheet_id);
            $this->assertSame(2, $new->version);
            $this->assertSame($original->kind, $new->kind);
            $this->assertContains('previous_basis_unrecorded', $new->basis['rectification']['changed']);
            $this->assertSame($old->basis_hash, $new->basis['rectification']['previous_basis_hash']);
            $this->assertNotNull($new->basis['profile']);
        });

        $props = $this->historyProps();
        $this->assertArrayNotHasKey('is_legacy', $props['moments'][0]['versions'][0]);
        $this->assertTrue($props['moments'][0]['versions'][1]['is_legacy']);
    }

    #[Test]
    public function an_accumulated_only_moment_can_be_rectified_and_a_converted_one_can_be_annulled(): void
    {
        [$class] = $this->context();
        $accumulated = $this->legacySheet(ClassificationScope::Accumulated);
        $this->travelTo(Carbon::parse('2026-12-08 09:00:00'));
        $period = $this->legacySheet(label: 'Revisão');
        $this->convert();

        $first = $this->momentOf($accumulated);
        $this->act()
            ->post("/classes/{$class->ulid}/momentos/{$first->ulid}/retificar", ['reason' => 'As duas leituras de hoje.'])
            ->assertSessionHasNoErrors();
        $this->assertNotNull($this->asTenant(fn () => AssessmentMoment::query()->where('rectifies_id', $first->id)->firstOrFail())->period_sheet_id);

        $second = $this->momentOf($period);
        $this->act()
            ->post("/classes/{$class->ulid}/momentos/{$second->ulid}/anular", ['reason' => 'Guardada por engano.'])
            ->assertSessionHasNoErrors();
        $this->assertSame(AssessmentMomentStatus::Annulled, $this->asTenant(fn () => AssessmentMoment::query()->findOrFail($second->id))->status);
    }

    #[Test]
    public function the_comparison_reads_the_reading_a_converted_moment_has_and_says_there_is_none_for_the_other(): void
    {
        [$class] = $this->context();
        $legacy = $this->legacySheet();
        $this->travelTo(Carbon::parse('2026-12-14 09:00:00'));
        [, $period] = $this->context();
        $this->act()->post("/classes/{$class->ulid}/pauta-avaliacao/{$period->ulid}/guardar", [
            'moment_label' => 'Revisão nativa', 'effective_at' => $period->starts_on->copy()->addDays(60)->toDateString(), 'scope' => 'period',
        ])->assertRedirect();
        $this->convert();
        $native = $this->asTenant(fn () => AssessmentMoment::query()->where('label', 'Revisão nativa')->firstOrFail());
        $legacyMoment = $this->momentOf($legacy);

        $compare = fn (string $reading): array => $this->act()
            ->get("/classes/{$class->ulid}/pauta-avaliacao/historico/comparar?".http_build_query(['momentos' => [$legacyMoment->ulid, $native->ulid], 'leitura' => $reading]))
            ->assertOk()->viewData('page')['props']['comparison'];

        $period = $compare('period');
        $this->assertSame([$legacyMoment->ulid, $native->ulid], array_column($period['moments'], 'ulid'));
        $this->assertSame('unknown', $period['moments'][1]['comparability']['status']);
        $this->assertSame([], array_filter($period['class_variations'] ?? [], fn ($variation): bool => $variation !== null));

        $accumulated = $compare('accumulated');
        $this->assertSame([$native->ulid], array_column($accumulated['moments'], 'ulid'));
        $this->assertSame($legacyMoment->ulid, $accumulated['excluded'][0]['ulid']);
        $this->assertSame('legacy_no_reading', $accumulated['excluded'][0]['reason']);
        $this->assertStringContainsString('Sem leitura', $accumulated['excluded'][0]['reason_label']);
    }

    #[Test]
    public function the_migration_refuses_to_go_back_while_a_converted_moment_exists(): void
    {
        $migration = require base_path('database/migrations/2026_12_08_000100_allow_legacy_conversion_moment_origin.php');

        // Sem momentos convertidos, reverter é inofensivo.
        $migration->down();
        $migration->up();

        $this->legacySheet();
        $this->convert();

        try {
            $migration->down();
            $this->fail('A migração devia recusar-se a reverter.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('convertidos', $exception->getMessage());
        }

        $this->assertCount(1, $this->moments());
    }
}
