<?php

namespace Tests\Feature\Assessment\Moments;

use App\Domain\Export\GeneratedExportFile;
use App\Models\AcademicPeriod;
use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentKind;
use App\Models\AssessmentMomentOrigin;
use App\Models\AssessmentMomentStatus;
use App\Models\AuditEvent;
use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\ClassificationStatus;
use App\Models\EvaluationSheetExport;
use App\Models\InterimAssessment;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\SchoolClass;
use App\Models\SheetMomentKind;
use App\Models\StudentItemScore;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Assessment\Advanced\BuildAssessmentTimeline;
use App\Services\Assessment\BuildClassSynopsis;
use App\Services\Assessment\BuildEvaluationSheet;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Services\Assessment\ConfirmClassification;
use App\Services\Assessment\Moments\SuggestFormalMoments;
use App\Services\Assessment\ProposeClassifications;
use App\Support\Assessment\AssessmentInterval;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Momentos formais do ano letivo (E08, segunda etapa): sugestão, final do ano,
 * consolidação ao publicar e coerência da consulta com as versões.
 *
 * O calendário da demonstração: 1.º Semestre 14/09/2026–29/01/2027 e
 * 2.º Semestre 01/02/2027–16/06/2027. O relógio fixa-se ANTES de qualquer
 * dado; as leituras da sugestão recebem a data como argumento.
 */
class FormalMomentsTest extends TestCase
{
    use RefreshDatabase;

    protected User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        // O relógio ANTES de qualquer dado: os dados nascem na data do teste,
        // seja qual for o dia em que a suite corre.
        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function asTenant(callable $callback, ?User $user = null): mixed
    {
        return app(CurrentOrganization::class)->runFor(($user ?? $this->teacher)->personalOrganization(), $callback);
    }

    private function class(): SchoolClass
    {
        return $this->asTenant(fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail());
    }

    private function period(int $sequence): AcademicPeriod
    {
        return $this->asTenant(fn (): AcademicPeriod => $this->class()->academicYear->periods()->where('sequence', $sequence)->firstOrFail());
    }

    /** O título estrutural do final de ano. */
    private function yearTitle(): string
    {
        return $this->asTenant(fn (): string => app(CaptureEvaluationSheet::class)->yearFinalTitle($this->class()->academicYear));
    }

    private function titleOf(int $sequence, SheetMomentKind $kind): string
    {
        return app(CaptureEvaluationSheet::class)->suggestedLabel($this->period($sequence), $kind);
    }

    /** Guarda a pauta de uma unidade, no separador pedido. */
    private function savePeriod(int $sequence, string $label, string $date, string $scope = 'period', ?string $moment = null): TestResponse
    {
        $class = $this->class();
        $period = $this->period($sequence);

        return $this->actingAs($this->teacher)->post(
            "/classes/{$class->ulid}/pauta-avaliacao/{$period->ulid}/guardar",
            array_filter([
                'moment_label' => $label,
                'effective_at' => $date,
                'scope' => $scope,
                'moment' => $moment,
            ]),
        );
    }

    private function saveFinal(): TestResponse
    {
        return $this->savePeriod(1, $this->titleOf(1, SheetMomentKind::Final), '2026-10-14');
    }

    /**
     * Os estados como «tipo:unidade» => estado, à data dada.
     *
     * @return array<string, string>
     */
    private function states(string $now, ?SchoolClass $class = null): array
    {
        return $this->asTenant(function () use ($now, $class): array {
            $items = app(SuggestFormalMoments::class)->for($class ?? $this->class(), Carbon::parse($now));

            $states = [];
            foreach ($items as $item) {
                $states[$item['type'].':'.($item['type'] === 'year_final' ? 'ano' : $item['unit_label'])] = $item['state'];
            }

            return $states;
        });
    }

    private function moment(): AssessmentMoment
    {
        return $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()->orderByDesc('id')->firstOrFail());
    }

    private function correctAScore(): void
    {
        $this->asTenant(function (): void {
            StudentItemScore::query()->where('result_state', 'assessed')->orderBy('id')->firstOrFail()->update(['points_earned' => 1]);
        });
    }

    private function rectify(AssessmentMoment $moment): TestResponse
    {
        $class = $this->class();

        return $this->actingAs($this->teacher)->post(
            "/classes/{$class->ulid}/momentos/{$moment->ulid}/retificar",
            ['reason' => 'Corrigi a classificação da Carolina.'],
        );
    }

    /** Propõe e confirma a classificação da Carolina no âmbito pedido. */
    private function confirmCarolina(ClassificationScope $scope = ClassificationScope::Period): void
    {
        $this->asTenant(function () use ($scope): void {
            $class = $this->class();
            $period = $this->period(1);

            app(ProposeClassifications::class)->forPeriod($class, $period, $scope);

            $carolina = Classification::query()
                ->where('academic_period_id', $period->id)
                ->where('scope', $scope)
                ->get()
                ->first(fn (Classification $classification): bool => $classification->enrollment->student->identity->display_name === 'Carolina Nunes');

            app(ConfirmClassification::class)->confirm($carolina, $this->teacher);
        });
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function publish(ClassificationScope $scope = ClassificationScope::Period, array $extra = []): TestResponse
    {
        $class = $this->class();
        $period = $this->period(1);

        return $this->actingAs($this->teacher)->post("/classes/{$class->ulid}/classifications/{$period->ulid}/publish", ['scope' => $scope->value, ...$extra]);
    }

    private function subscribe(string $plan): void
    {
        OrganizationSubscription::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $this->teacher->personalOrganization()->id],
            ['plan_id' => Plan::where('key', $plan)->firstOrFail()->id, 'status' => SubscriptionStatus::Active, 'starts_at' => Carbon::parse('2026-01-01 00:00:00'), 'ends_at' => null],
        );
        app(Entitlements::class)->flush();
    }

    private function momentCount(): int
    {
        return $this->asTenant(fn (): int => AssessmentMoment::query()->count());
    }

    // ------------------------------------------------------ A. as sugestões

    #[Test]
    public function the_states_follow_the_calendar_of_the_school_year(): void
    {
        // O 1.º Semestre a decorrer: o intercalar sugere-se, o final ainda não chegou.
        $this->assertSame([
            'interim:1.º Semestre' => 'to_consolidate',
            'period_final:1.º Semestre' => 'not_yet',
            'interim:2.º Semestre' => 'not_yet',
            'period_final:2.º Semestre' => 'not_yet',
            'year_final:ano' => 'not_yet',
        ], $this->states('2026-12-15'));

        // O 1.º Semestre terminou sem intercalar: não realizado, sem alarme; o
        // final por consolidar; o 2.º Semestre já arrancou e o seu intercalar sugere-se.
        $this->assertSame([
            'interim:1.º Semestre' => 'not_done',
            'period_final:1.º Semestre' => 'to_consolidate',
            'interim:2.º Semestre' => 'to_consolidate',
            'period_final:2.º Semestre' => 'not_yet',
            'year_final:ano' => 'not_yet',
        ], $this->states('2027-02-10'));
    }

    #[Test]
    public function the_last_day_of_a_unit_counts_as_the_final_phase_like_the_sheet_does(): void
    {
        // A mesma regra da Pauta (`SheetMomentKind::closes`): no último dia a
        // unidade já prepara o final.
        $states = $this->states('2027-01-29');

        $this->assertSame('to_consolidate', $states['period_final:1.º Semestre']);
        $this->assertSame('not_done', $states['interim:1.º Semestre']);
    }

    #[Test]
    public function a_unit_that_ended_without_interim_is_not_done_and_never_to_consolidate(): void
    {
        $states = $this->states('2027-03-01');

        $this->assertSame('not_done', $states['interim:1.º Semestre']);
        $this->assertSame('to_consolidate', $states['interim:2.º Semestre']);
    }

    #[Test]
    public function the_year_final_is_to_consolidate_once_the_last_unit_ended(): void
    {
        $this->assertSame('not_yet', $this->states('2027-06-15')['year_final:ano']);

        $states = $this->states('2027-06-16');

        $this->assertSame('to_consolidate', $states['year_final:ano']);
        $this->assertSame('to_consolidate', $states['period_final:2.º Semestre']);
        $this->assertSame('not_done', $states['interim:2.º Semestre']);
    }

    #[Test]
    public function a_valid_moment_is_consolidated_and_the_suggestion_names_it(): void
    {
        $this->saveFinal()->assertRedirect();

        $states = $this->states('2027-02-10');
        $this->assertSame('consolidated', $states['period_final:1.º Semestre']);

        $item = $this->asTenant(fn (): array => collect(app(SuggestFormalMoments::class)->for($this->class(), Carbon::parse('2027-02-10')))
            ->firstWhere('key', 'period_final:'.$this->period(1)->ulid));

        $this->assertSame($this->moment()->ulid, $item['moment_ulid']);
        $this->assertNull($item['href']);
    }

    #[Test]
    public function an_interim_counts_from_any_origin(): void
    {
        $this->savePeriod(1, $this->titleOf(1, SheetMomentKind::Interim), '2026-10-14', moment: 'interim')->assertRedirect();
        $this->assertSame('consolidated', $this->states('2026-12-15')['interim:1.º Semestre']);

        // A avaliação intercalar (outra origem) do 2.º Semestre.
        $class = $this->class();
        $this->travelTo(Carbon::parse('2027-03-01 10:00:00'));
        $this->actingAs($this->teacher)->post("/classes/{$class->ulid}/avaliacoes-intercalares", [
            'academic_period_id' => $this->period(2)->id,
            'reference_date' => '2027-02-20',
            'name' => 'Intercalar de fevereiro',
        ])->assertRedirect();

        $this->assertSame('consolidated', $this->states('2027-03-01')['interim:2.º Semestre']);
    }

    #[Test]
    public function a_superseded_version_does_not_count_but_its_valid_version_does(): void
    {
        $this->saveFinal()->assertRedirect();
        $first = $this->moment();

        $this->correctAScore();
        $this->rectify($first)->assertSessionHasNoErrors();

        $second = $this->moment();

        $this->assertNotSame($first->id, $second->id);
        $this->asTenant(fn () => $this->assertSame(AssessmentMomentStatus::Superseded, $first->fresh()->status));

        $item = $this->asTenant(fn (): array => collect(app(SuggestFormalMoments::class)->for($this->class(), Carbon::parse('2027-02-10')))
            ->firstWhere('key', 'period_final:'.$this->period(1)->ulid));

        $this->assertSame('consolidated', $item['state']);
        $this->assertSame($second->ulid, $item['moment_ulid']);
    }

    #[Test]
    public function a_chain_with_no_valid_version_is_not_consolidated(): void
    {
        $this->saveFinal()->assertRedirect();
        $moment = $this->moment();

        // Só o estado, como a retificação o faz: nenhuma versão válida sobra.
        $this->asTenant(fn () => $moment->update(['status' => AssessmentMomentStatus::Superseded, 'superseded_at' => now()]));

        $this->assertSame('to_consolidate', $this->states('2027-02-10')['period_final:1.º Semestre']);
    }

    #[Test]
    public function a_custom_title_is_not_a_formal_moment(): void
    {
        $this->savePeriod(1, 'Conselho de Turma — dezembro', '2026-10-14')->assertRedirect();

        $this->assertSame('custom', $this->moment()->kind->value);
        $this->assertSame('to_consolidate', $this->states('2027-02-10')['period_final:1.º Semestre']);
    }

    #[Test]
    public function a_class_without_a_profile_has_no_suggestions(): void
    {
        $class = $this->class();

        $this->asTenant(fn () => $class->forceFill(['assessment_profile_version_id' => null])->saveQuietly());

        $this->assertSame([], $this->states('2027-02-10', $class->fresh()));
    }

    #[Test]
    public function an_archived_class_has_no_suggestions(): void
    {
        $class = $this->class();
        $this->asTenant(fn () => $class->forceFill(['archived_at' => now()])->saveQuietly());

        $this->assertSame([], $this->states('2027-02-10', $class->fresh()));
    }

    #[Test]
    public function a_class_without_assessed_results_has_no_suggestions(): void
    {
        $this->asTenant(fn () => StudentItemScore::query()->update(['result_state' => 'pending', 'points_earned' => null]));

        $this->assertSame([], $this->states('2027-02-10'));
    }

    #[Test]
    public function nothing_is_consolidated_by_reading_or_by_the_scheduler(): void
    {
        $class = $this->class();
        $period = $this->period(1);
        $this->travelTo(Carbon::parse('2027-06-20 10:00:00'));

        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/pauta-avaliacao/{$period->ulid}")->assertOk();
        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/pauta-avaliacao/{$period->ulid}?consolidar=year_final")->assertOk();
        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/pauta-avaliacao/historico")->assertOk();

        $this->assertSame(0, $this->momentCount());
        $this->asTenant(fn () => $this->assertSame(0, EvaluationSheetExport::query()->count()));

        // E nenhum comando agendado, observador, ouvinte ou tarefa o faz.
        foreach (['app/Console', 'app/Observers', 'app/Listeners', 'app/Jobs'] as $directory) {
            $root = base_path($directory);

            if (! is_dir($root)) {
                continue;
            }

            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $this->assertStringNotContainsString('ConsolidateAssessmentMoment', (string) file_get_contents($file->getPathname()), $file->getPathname());
                }
            }
        }

        $this->assertStringNotContainsString('ConsolidateAssessmentMoment', (string) file_get_contents(base_path('routes/console.php')));
    }

    #[Test]
    public function suggestions_are_isolated_between_organizations(): void
    {
        $this->saveFinal()->assertRedirect();
        $class = $this->class();

        $stranger = User::factory()->create();
        $items = $this->asTenant(fn (): array => app(SuggestFormalMoments::class)->for($class, Carbon::parse('2027-02-10')), $stranger);

        // A turma de outra organização nem é lida: nenhum momento dela conta.
        $this->assertNotContains('consolidated', array_column($items, 'state'));
    }

    // -------------------------------------------------- páginas (props)

    #[Test]
    public function the_sheet_warns_about_the_final_of_the_open_unit_and_offers_to_consolidate(): void
    {
        $class = $this->class();
        $first = $this->period(1);
        $this->travelTo(Carbon::parse('2027-02-10 10:00:00'));

        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/pauta-avaliacao/{$first->ulid}")
            ->assertInertia(fn (Assert $page) => $page
                ->component('evaluation-sheets/Show')
                ->has('formalMoments', 1)
                ->where('formalMoments.0.type', 'period_final')
                ->where('formalMoments.0.state', 'to_consolidate')
                ->where('formalMoments.0.title', $this->titleOf(1, SheetMomentKind::Final))
                ->where('formalMoments.0.href', "/classes/{$class->ulid}/pauta-avaliacao/{$first->ulid}?consolidar=period_final"));

        // O 2.º Semestre decorre: nada por consolidar nele.
        $second = $this->period(2);
        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/pauta-avaliacao/{$second->ulid}")
            ->assertInertia(fn (Assert $page) => $page->has('formalMoments', 0));
    }

    #[Test]
    public function the_last_unit_offers_the_final_of_the_year_with_its_structural_title(): void
    {
        $class = $this->class();
        $last = $this->period(2);
        $this->travelTo(Carbon::parse('2027-06-20 10:00:00'));

        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/pauta-avaliacao/{$last->ulid}?consolidar=year_final")
            ->assertInertia(fn (Assert $page) => $page
                ->where('saveDefaults.consolidating', 'year_final')
                ->where('saveDefaults.moment_label', $this->yearTitle())
                ->where('saveDefaults.year_final_title', $this->yearTitle())
                ->where('saveDefaults.moment_titles', fn ($titles) => collect($titles)->contains($this->yearTitle()))
                ->where('moment', 'final')
                ->has('formalMoments', 2));

        $this->assertStringContainsString($class->academicYear->label, $this->yearTitle());
    }

    #[Test]
    public function the_year_title_is_only_offered_in_the_last_unit(): void
    {
        $class = $this->class();
        $first = $this->period(1);

        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/pauta-avaliacao/{$first->ulid}?consolidar=year_final")
            ->assertInertia(fn (Assert $page) => $page
                ->where('saveDefaults.consolidating', null)
                ->where('saveDefaults.year_final_title', null)
                ->where('saveDefaults.moment_titles', fn ($titles) => ! collect($titles)->contains($this->yearTitle())));
    }

    #[Test]
    public function the_history_lists_the_formal_moments_of_the_year_with_their_state(): void
    {
        $class = $this->class();
        $this->saveFinal()->assertRedirect();
        $this->travelTo(Carbon::parse('2027-02-10 10:00:00'));

        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/pauta-avaliacao/historico")
            ->assertInertia(fn (Assert $page) => $page
                ->component('evaluation-sheets/History')
                ->has('formalMoments', 5)
                ->where('formalMoments.0.state', 'not_done')
                ->where('formalMoments.1.state', 'consolidated')
                ->where('formalMoments.1.href', null)
                ->where('formalMoments.2.state', 'to_consolidate')
                ->where('formalMoments.2.href', "/classes/{$class->ulid}/pauta-avaliacao/{$this->period(2)->ulid}?momento=interim")
                ->where('formalMoments.4.type', 'year_final'));
    }

    // ------------------------------------------------------ B. final do ano

    #[Test]
    public function saving_the_last_unit_with_the_year_title_is_a_year_final_with_both_readings(): void
    {
        $this->travelTo(Carbon::parse('2027-06-20 10:00:00'));

        $this->savePeriod(2, $this->yearTitle(), '2027-06-16')->assertRedirect();

        $moment = $this->moment()->load(['periodSheet', 'accumulatedSheet']);

        $this->assertSame(AssessmentMomentKind::YearFinal, $moment->kind);
        $this->assertSame($this->period(2)->id, $moment->academic_period_id);
        $this->assertSame(ClassificationScope::Period, $moment->periodSheet->scope);
        $this->assertSame(ClassificationScope::Accumulated, $moment->accumulatedSheet->scope);
        $this->assertSame('Final do ano letivo', $moment->kind->label());
        $this->assertSame('consolidated', $this->states('2027-06-20')['year_final:ano']);
        // O final da unidade continua por consolidar: são dois momentos.
        $this->assertSame('to_consolidate', $this->states('2027-06-20')['period_final:2.º Semestre']);
    }

    #[Test]
    public function the_year_title_in_another_unit_is_only_a_custom_title(): void
    {
        $this->savePeriod(1, $this->yearTitle(), '2026-10-14')->assertRedirect();

        $this->assertSame(AssessmentMomentKind::Custom, $this->moment()->kind);
    }

    #[Test]
    public function the_year_title_in_the_interim_tab_stays_an_interim(): void
    {
        $this->travelTo(Carbon::parse('2027-03-01 10:00:00'));

        $this->savePeriod(2, $this->yearTitle(), '2027-02-20', moment: 'interim')->assertRedirect();

        $this->assertSame(AssessmentMomentKind::Interim, $this->moment()->kind);
    }

    #[Test]
    public function a_year_final_can_be_rectified_and_stays_a_year_final(): void
    {
        $this->travelTo(Carbon::parse('2027-06-20 10:00:00'));
        $this->savePeriod(2, $this->yearTitle(), '2027-06-16')->assertRedirect();
        $first = $this->moment();

        $this->correctAScore();
        $this->rectify($first)->assertSessionHasNoErrors();

        $this->assertSame(AssessmentMomentKind::YearFinal, $this->moment()->kind);
        $this->assertSame(2, $this->moment()->version);
    }

    // -------------------------------------------- C. consolidar ao publicar

    #[Test]
    public function publishing_consolidates_the_period_final_once_in_the_same_operation(): void
    {
        // A unidade já terminou (29/01/2027): publicar consolida sem passo extra.
        $this->travelTo(Carbon::parse('2027-02-10 10:00:00'));
        $this->confirmCarolina();

        $response = $this->publish();
        $response->assertRedirect();
        $response->assertSessionHas('inertia.flash_data', fn ($flash) => str_contains($flash['toast']['message'], 'O momento final do período ficou consolidado.'));

        $this->asTenant(function (): void {
            $this->assertSame(1, AssessmentMoment::query()->count());
            $this->assertSame(2, EvaluationSheetExport::query()->count());

            $moment = AssessmentMoment::query()->with(['periodSheet', 'accumulatedSheet'])->firstOrFail();
            $period = $this->period(1);

            $this->assertSame(AssessmentMomentKind::PeriodFinal, $moment->kind);
            $this->assertSame(AssessmentMomentOrigin::ClassificationPublish, $moment->origin);
            $this->assertSame($this->titleOf(1, SheetMomentKind::Final), $moment->label);
            $this->assertSame(app(CaptureEvaluationSheet::class)->defaultEffectiveDate($period)->toDateString(), $moment->reference_date->toDateString());
            $this->assertSame($this->teacher->id, $moment->confirmed_by);
            $this->assertSame(AssessmentMomentStatus::Valid, $moment->status);
            $ids = [$moment->periodSheet->scope, $moment->accumulatedSheet->scope];
            $this->assertSame([ClassificationScope::Period, ClassificationScope::Accumulated], $ids);
            $this->assertSame(ClassificationStatus::Published, Classification::query()->where('status', ClassificationStatus::Published)->firstOrFail()->status);
        });

        // Dois factos distintos, cada um com o seu evento, e nenhum duplicado.
        $this->assertSame(1, AuditEvent::query()->where('event', 'classification.published')->count());
        $consolidated = AuditEvent::query()->where('event', 'assessment_moment.consolidated')->get();
        $this->assertCount(1, $consolidated);
        $this->assertSame('classification_publish', $consolidated->first()->properties['origin']);
        $this->assertSame('period_final', $consolidated->first()->properties['kind']);

        $this->assertSame('consolidated', $this->states('2027-02-10')['period_final:1.º Semestre']);
    }

    #[Test]
    public function publishing_both_scopes_creates_a_single_moment(): void
    {
        $this->travelTo(Carbon::parse('2027-02-10 10:00:00'));
        $this->confirmCarolina(ClassificationScope::Period);
        $this->confirmCarolina(ClassificationScope::Accumulated);

        $this->publish(ClassificationScope::Period)->assertRedirect();
        $second = $this->publish(ClassificationScope::Accumulated);
        $second->assertRedirect();
        $second->assertSessionHas('inertia.flash_data', fn ($flash) => ! str_contains($flash['toast']['message'], 'consolidado'));

        $this->assertSame(1, $this->momentCount());
        $this->assertSame(2, AuditEvent::query()->where('event', 'classification.published')->count());
        $this->assertSame(1, AuditEvent::query()->where('event', 'assessment_moment.consolidated')->count());
        $this->asTenant(fn () => $this->assertSame(2, EvaluationSheetExport::query()->count()));
    }

    #[Test]
    public function publishing_with_a_valid_period_final_does_not_duplicate_it(): void
    {
        $this->saveFinal()->assertRedirect();
        $this->confirmCarolina();

        $response = $this->publish();
        $response->assertSessionHas('inertia.flash_data', fn ($flash) => ! str_contains($flash['toast']['message'], 'consolidado'));

        $this->assertSame(1, $this->momentCount());
        $this->asTenant(fn () => $this->assertSame(2, EvaluationSheetExport::query()->count()));
        $this->assertSame(1, AuditEvent::query()->where('event', 'assessment_moment.consolidated')->count());
    }

    #[Test]
    public function publishing_with_nothing_to_publish_consolidates_nothing(): void
    {
        $this->publish()->assertRedirect();

        $this->assertSame(0, $this->momentCount());
    }

    #[Test]
    public function a_capture_that_cannot_be_made_never_blocks_the_publication(): void
    {
        $this->confirmCarolina();

        // O período só começa depois de hoje: a data de referência por omissão
        // seria futura, e a captura recusa-a (recusa esperada, não um erro).
        $this->asTenant(fn () => $this->period(1)->forceFill(['starts_on' => '2027-01-01'])->saveQuietly());

        $response = $this->publish(extra: ['consolidate_final' => true]);
        $response->assertRedirect();
        $response->assertSessionHasNoErrors();
        $response->assertSessionHas('inertia.flash_data', fn ($flash) => $flash['toast']['type'] === 'success'
            && ! str_contains($flash['toast']['message'], 'consolidado'));

        $this->assertSame(0, $this->momentCount());
        $this->asTenant(function (): void {
            $this->assertSame(0, EvaluationSheetExport::query()->count());
            $this->assertSame(1, Classification::query()->where('status', ClassificationStatus::Published)->count());
        });
        $this->assertSame(1, AuditEvent::query()->where('event', 'classification.published')->count());
        $this->assertSame(0, AuditEvent::query()->where('event', 'assessment_moment.consolidated')->count());
    }

    #[Test]
    public function an_unexpected_failure_in_the_consolidation_rolls_it_back_and_keeps_the_publication(): void
    {
        $this->app->bind(CaptureEvaluationSheet::class, fn ($app) => new class($app->make(BuildEvaluationSheet::class)) extends CaptureEvaluationSheet
        {
            public function capture(
                SchoolClass $class,
                AcademicPeriod $period,
                ClassificationScope $scope,
                string $momentLabel,
                Carbon $effectiveAt,
                User $author,
                string $adapter = 'snapshot',
                array $extraWarnings = [],
                ?GeneratedExportFile $file = null,
                SheetMomentKind $moment = SheetMomentKind::Final,
                ?AssessmentInterval $interval = null,
                array $extraPayload = [],
            ): EvaluationSheetExport {
                $export = parent::capture($class, $period, $scope, $momentLabel, $effectiveAt, $author, $adapter, $extraWarnings, $file, $moment, $interval, $extraPayload);

                if ($scope === ClassificationScope::Period) {
                    throw new RuntimeException('a segunda captura falhou');
                }

                return $export;
            }
        });

        $this->confirmCarolina();

        $this->publish(extra: ['consolidate_final' => true])->assertRedirect();

        $this->assertSame(0, $this->momentCount());
        $this->asTenant(function (): void {
            // A companheira capturou-se e foi desfeita com a transação da consolidação.
            $this->assertSame(0, EvaluationSheetExport::query()->count());
            $this->assertSame(1, Classification::query()->where('status', ClassificationStatus::Published)->count());
        });
    }

    #[Test]
    public function the_classification_publish_origin_has_a_label_and_is_accepted_by_the_record(): void
    {
        $this->assertSame('Classificações publicadas', AssessmentMomentOrigin::ClassificationPublish->label());
        $this->assertSame('classification_publish', AssessmentMomentOrigin::ClassificationPublish->value);
    }

    // ----------------------------------------- D. consulta e versões

    #[Test]
    public function the_timeline_reads_only_the_valid_version_of_a_moment(): void
    {
        $this->subscribe('pro');
        $this->saveFinal()->assertRedirect();
        $first = $this->moment();
        $this->correctAScore();
        $this->rectify($first)->assertSessionHasNoErrors();

        $kept = $this->asTenant(function (): array {
            $timeline = app(BuildAssessmentTimeline::class)->for($this->class());

            return collect($timeline['points'] ?? [])->where('kind', 'kept_moment')->pluck('key')->values()->all();
        });

        $valid = $this->moment();
        $this->assertSame(['moment:'.$valid->periodSheet->ulid], $kept);
        $this->assertNotContains('moment:'.$first->periodSheet->ulid, $kept);
        // A pauta companheira nunca aparece como um ponto à parte.
        $this->assertNotContains('moment:'.$valid->accumulatedSheet->ulid, $kept);
    }

    #[Test]
    public function the_superseded_sheets_are_out_of_the_in_force_scope_but_still_open_unchanged(): void
    {
        $this->saveFinal()->assertRedirect();
        $first = $this->moment()->load(['periodSheet', 'accumulatedSheet']);
        $hashBefore = $first->periodSheet->payload_hash;

        $this->correctAScore();
        $this->rectify($first)->assertSessionHasNoErrors();

        $this->asTenant(function () use ($first, $hashBefore): void {
            $inForce = EvaluationSheetExport::query()->inForce()->pluck('id')->all();

            $this->assertNotContains($first->period_sheet_id, $inForce);
            $this->assertNotContains($first->accumulated_sheet_id, $inForce);
            $this->assertCount(2, $inForce);

            // Nada se reescreve: o conteúdo da versão substituída é o mesmo.
            $this->assertSame($hashBefore, EvaluationSheetExport::query()->findOrFail($first->period_sheet_id)->payload_hash);
            $this->assertTrue(EvaluationSheetExport::query()->findOrFail($first->period_sheet_id)->isIntact());
        });

        $class = $this->class();
        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/pauta-avaliacao/historico/{$first->periodSheet->ulid}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('evaluation-sheets/Snapshot')
                ->where('moment.is_valid', false)
                ->where('integrityFailure', null));
    }

    #[Test]
    public function the_class_synopsis_reads_only_the_valid_sheet_of_a_moment(): void
    {
        $this->saveFinal()->assertRedirect();
        $first = $this->moment();
        $this->correctAScore();
        $this->rectify($first)->assertSessionHasNoErrors();

        $periods = $this->asTenant(fn () => $this->class()->academicYear->periods()->get());
        $snapshots = $this->asTenant(function () use ($periods): array {
            $service = app(BuildClassSynopsis::class);
            $method = new \ReflectionMethod($service, 'structuralSnapshots');

            return $method->invoke($service, $this->class(), $periods);
        });

        $this->assertCount(1, $snapshots);
        $this->assertSame($this->moment()->period_sheet_id, reset($snapshots)->id);
    }

    #[Test]
    public function the_interim_lists_offer_only_the_interim_in_force(): void
    {
        $class = $this->class();
        $this->actingAs($this->teacher)->post("/classes/{$class->ulid}/avaliacoes-intercalares", [
            'academic_period_id' => $this->period(1)->id,
            'reference_date' => '2026-11-15',
            'name' => 'Intercalar de novembro',
        ])->assertRedirect();
        $first = $this->moment();

        $this->correctAScore();
        $this->rectify($first)->assertSessionHasNoErrors();

        $old = $this->asTenant(fn (): InterimAssessment => InterimAssessment::query()->findOrFail($first->interim_assessment_id));
        $current = $this->asTenant(fn (): InterimAssessment => InterimAssessment::query()->findOrFail($this->moment()->interim_assessment_id));

        $this->asTenant(function () use ($old, $current): void {
            $this->assertSame([$current->id], InterimAssessment::query()->inForce()->pluck('id')->all());
            $this->assertContains($old->id, InterimAssessment::query()->pluck('id')->all());
        });

        // Estatística: só a que está em vigor.
        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/results/estatistica")
            ->assertInertia(fn (Assert $page) => $page
                ->has('interimAssessments', 1)
                ->where('interimAssessments.0.ulid', $current->ulid));

        // A substituída continua a abrir-se, e diz que o foi; não se compara.
        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/avaliacoes-intercalares/{$old->ulid}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('moment.is_valid', false));
        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/avaliacoes-intercalares/{$old->ulid}/comparar")->assertNotFound();
        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/avaliacoes-intercalares/{$current->ulid}/comparar")->assertOk();
    }
}
