<?php

namespace Tests\Feature\Assessment\Moments;

use App\Domain\Export\GeneratedExportFile;
use App\Models\AcademicPeriod;
use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentKind;
use App\Models\AssessmentMomentOrigin;
use App\Models\AssessmentMomentStatus;
use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\ClassificationStatus;
use App\Models\EvaluationSheetExport;
use App\Models\SchoolClass;
use App\Models\SheetMomentKind;
use App\Models\StudentItemScore;
use App\Models\User;
use App\Services\Assessment\BuildEvaluationSheet;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Services\Assessment\ConfirmClassification;
use App\Services\Assessment\Moments\CaptureYearSynthesis;
use App\Services\Assessment\Moments\SuggestFormalMoments;
use App\Services\Assessment\ProposeClassifications;
use App\Support\Assessment\AssessmentInterval;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * E08, conclusão (PR B): publicar a meio da unidade, final do ano e final da
 * última unidade numa só operação, e o Quadro Síntese no final do ano.
 *
 * O calendário da demonstração: 1.º Semestre 14/09/2026–29/01/2027 e
 * 2.º Semestre 01/02/2027–16/06/2027. O relógio fixa-se ANTES de qualquer dado.
 */
class ClosingFinalsTest extends TestCase
{
    use RefreshDatabase;

    protected User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        // O relógio ANTES de qualquer dado: os dados nascem na data do teste,
        // seja qual for o dia em que a suite corre.
        $this->travelTo(Carbon::parse('2026-12-04 09:00:00'));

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

    private function yearTitle(): string
    {
        return $this->asTenant(fn (): string => app(CaptureEvaluationSheet::class)->yearFinalTitle($this->class()->academicYear));
    }

    private function finalTitle(int $sequence): string
    {
        return app(CaptureEvaluationSheet::class)->suggestedLabel($this->period($sequence), SheetMomentKind::Final);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function save(int $sequence, string $label, string $date, array $extra = [], ?User $as = null): TestResponse
    {
        $class = $this->class();
        $period = $this->period($sequence);

        return $this->actingAs($as ?? $this->teacher)->post(
            "/classes/{$class->ulid}/pauta-avaliacao/{$period->ulid}/guardar",
            ['moment_label' => $label, 'effective_at' => $date, 'scope' => 'period', ...$extra],
        );
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function publish(array $extra = []): TestResponse
    {
        $class = $this->class();
        $period = $this->period(1);

        return $this->actingAs($this->teacher)->post("/classes/{$class->ulid}/classifications/{$period->ulid}/publish", ['scope' => 'period', ...$extra]);
    }

    private function confirmCarolina(): void
    {
        $this->asTenant(function (): void {
            $class = $this->class();
            $period = $this->period(1);

            app(ProposeClassifications::class)->forPeriod($class, $period, ClassificationScope::Period);

            $carolina = Classification::query()
                ->where('academic_period_id', $period->id)
                ->where('scope', ClassificationScope::Period)
                ->get()
                ->first(fn (Classification $classification): bool => $classification->enrollment->student->identity->display_name === 'Carolina Nunes');

            app(ConfirmClassification::class)->confirm($carolina, $this->teacher);
        });
    }

    private function momentCount(): int
    {
        return $this->asTenant(fn (): int => AssessmentMoment::query()->count());
    }

    private function yearFinal(): AssessmentMoment
    {
        return $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()->where('kind', AssessmentMomentKind::YearFinal)->orderByDesc('id')->firstOrFail());
    }

    private function correctAScore(): void
    {
        $this->asTenant(function (): void {
            StudentItemScore::query()->where('result_state', 'assessed')->orderBy('id')->firstOrFail()->update(['points_earned' => 1]);
        });
    }

    // ------------------------------------------------ 3. publicar a meio

    #[Test]
    public function publishing_in_the_middle_of_the_unit_does_not_consolidate(): void
    {
        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));
        $this->confirmCarolina();

        $response = $this->publish();
        $response->assertRedirect();
        $response->assertSessionHas('inertia.flash_data', fn ($flash) => ! str_contains($flash['toast']['message'], 'consolidado'));

        $this->assertSame(0, $this->momentCount());
        $this->asTenant(fn () => $this->assertSame(1, Classification::query()->where('status', ClassificationStatus::Published)->count()));
    }

    #[Test]
    public function publishing_in_the_middle_of_the_unit_with_the_confirmation_consolidates(): void
    {
        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));
        $this->confirmCarolina();

        $response = $this->publish(['consolidate_final' => true]);
        $response->assertSessionHas('inertia.flash_data', fn ($flash) => str_contains($flash['toast']['message'], 'O momento final do período ficou consolidado.'));

        $moment = $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()->firstOrFail());
        $this->assertSame(AssessmentMomentKind::PeriodFinal, $moment->kind);
        $this->assertSame(AssessmentMomentOrigin::ClassificationPublish, $moment->origin);
        $this->assertSame(1, $this->momentCount());
    }

    #[Test]
    public function a_closed_unit_consolidates_on_publish_without_the_confirmation(): void
    {
        $this->travelTo(Carbon::parse('2027-02-10 10:00:00'));
        $this->confirmCarolina();

        $this->publish(['consolidate_final' => false])->assertRedirect();

        $this->assertSame(1, $this->momentCount());
    }

    #[Test]
    public function the_confirmation_is_ignored_when_a_valid_final_already_exists(): void
    {
        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));
        $this->save(1, $this->finalTitle(1), '2026-10-14')->assertRedirect();
        $this->confirmCarolina();

        $this->publish(['consolidate_final' => true])->assertRedirect();

        $this->assertSame(1, $this->momentCount());
        $this->asTenant(fn () => $this->assertSame(2, EvaluationSheetExport::query()->count()));
    }

    #[Test]
    public function a_malformed_confirmation_is_refused_and_nothing_is_published(): void
    {
        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));
        $this->confirmCarolina();

        $this->publish(['consolidate_final' => 'talvez'])->assertSessionHasErrors('consolidate_final');

        $this->asTenant(fn () => $this->assertSame(0, Classification::query()->where('status', ClassificationStatus::Published)->count()));
    }

    #[Test]
    public function the_classifications_page_says_what_publishing_does_to_the_final(): void
    {
        $class = $this->class();
        $first = $this->period(1);
        $url = "/classes/{$class->ulid}/classifications/{$first->ulid}";

        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));
        $this->actingAs($this->teacher)->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('finalMoment.state', 'optional')
            ->where('finalMoment.unit_label', $first->label));

        $this->travelTo(Carbon::parse('2027-02-10 10:00:00'));
        $this->actingAs($this->teacher)->get($url)->assertInertia(fn (Assert $page) => $page->where('finalMoment.state', 'automatic'));

        $this->save(1, $this->finalTitle(1), '2026-10-14')->assertRedirect();
        $this->actingAs($this->teacher)->get($url)->assertInertia(fn (Assert $page) => $page->where('finalMoment.state', 'consolidated'));
    }

    // ------------------------------------------- 4. uma só operação

    #[Test]
    public function saving_the_year_title_with_the_option_creates_both_finals_with_four_sheets(): void
    {
        $this->travelTo(Carbon::parse('2027-06-20 10:00:00'));

        $this->save(2, $this->yearTitle(), '2027-06-16', ['consolidate_also' => true])->assertRedirect();

        $this->asTenant(function (): void {
            $moments = AssessmentMoment::query()->orderBy('id')->get();
            $this->assertCount(2, $moments);
            $this->assertSame(4, EvaluationSheetExport::query()->count());

            $byKind = $moments->keyBy(fn (AssessmentMoment $moment): string => $moment->kind->value);
            $this->assertSame(['period_final', 'year_final'], $byKind->keys()->sort()->values()->all());

            foreach ($moments as $moment) {
                $this->assertSame('2027-06-16', $moment->reference_date->toDateString());
                $this->assertSame($this->teacher->id, $moment->confirmed_by);
                $this->assertSame(AssessmentMomentOrigin::EvaluationSheet, $moment->origin);
                $this->assertSame($this->period(2)->id, $moment->academic_period_id);
                $this->assertSame(AssessmentMomentStatus::Valid, $moment->status);
            }

            $this->assertSame($this->yearTitle(), $byKind['year_final']->label);
            $this->assertSame($this->finalTitle(2), $byKind['period_final']->label);
            // A pauta pedida continua a ser a de `id` mais alto.
            $this->assertSame($moments->max(fn (AssessmentMoment $moment): int => max($moment->period_sheet_id, $moment->accumulated_sheet_id)), $byKind['year_final']->period_sheet_id);
        });

        $states = collect(app(SuggestFormalMoments::class)->for($this->class(), Carbon::parse('2027-06-20')))->keyBy('key');
        $this->assertSame('consolidated', $states->first(fn (array $item) => $item['type'] === 'year_final')['state']);
        $this->assertSame('consolidated', $states->first(fn (array $item) => $item['type'] === 'period_final' && $item['unit_label'] === '2.º Semestre')['state']);
    }

    #[Test]
    public function saving_the_unit_title_with_the_option_also_creates_the_year_final(): void
    {
        $this->travelTo(Carbon::parse('2027-06-20 10:00:00'));

        $this->save(2, $this->finalTitle(2), '2027-06-16', ['consolidate_also' => true])->assertRedirect();

        $kinds = $this->asTenant(fn (): array => AssessmentMoment::query()->pluck('kind')->map(fn ($kind) => $kind->value)->sort()->values()->all());
        $this->assertSame(['period_final', 'year_final'], $kinds);
    }

    #[Test]
    public function without_the_option_only_one_moment_is_created(): void
    {
        $this->travelTo(Carbon::parse('2027-06-20 10:00:00'));

        $this->save(2, $this->yearTitle(), '2027-06-16')->assertRedirect();
        $this->save(2, $this->finalTitle(2), '2027-06-16', ['consolidate_also' => false])->assertRedirect();

        $this->assertSame(2, $this->momentCount());
    }

    #[Test]
    public function the_other_moment_is_never_duplicated(): void
    {
        $this->travelTo(Carbon::parse('2027-06-20 10:00:00'));
        $this->save(2, $this->yearTitle(), '2027-06-16')->assertRedirect();
        $sheetsBefore = $this->asTenant(fn (): int => EvaluationSheetExport::query()->count());

        // O final do ano já existe: guardar o final da unidade só cria o seu.
        $this->save(2, $this->finalTitle(2), '2027-06-16', ['consolidate_also' => true])->assertRedirect();

        $this->assertSame(2, $this->momentCount());
        $this->asTenant(fn () => $this->assertSame($sheetsBefore + 2, EvaluationSheetExport::query()->count()));
        $this->asTenant(fn () => $this->assertSame(1, AssessmentMoment::query()->where('kind', AssessmentMomentKind::YearFinal)->count()));
    }

    #[Test]
    public function the_server_ignores_the_option_outside_the_eligible_cases(): void
    {
        $this->travelTo(Carbon::parse('2027-06-20 10:00:00'));

        // Não é a última unidade.
        $this->save(1, $this->finalTitle(1), '2026-10-14', ['consolidate_also' => true])->assertRedirect();
        $this->assertSame(1, $this->momentCount());

        // Título personalizado na última unidade.
        $this->save(2, 'Conselho de Turma', '2027-06-16', ['consolidate_also' => true])->assertRedirect();
        $this->assertSame(2, $this->momentCount());

        // Separador intercalar.
        $this->save(2, $this->yearTitle(), '2027-06-16', ['consolidate_also' => true, 'moment' => 'interim'])->assertRedirect();
        $this->assertSame(3, $this->momentCount());
        $this->asTenant(fn () => $this->assertSame(0, AssessmentMoment::query()->where('kind', AssessmentMomentKind::YearFinal)->count()));
    }

    #[Test]
    public function the_single_operation_is_atomic(): void
    {
        $this->travelTo(Carbon::parse('2027-06-20 10:00:00'));
        $calls = 0;

        $this->app->bind(CaptureEvaluationSheet::class, function ($app) use (&$calls) {
            return new class($app->make(BuildEvaluationSheet::class), function () use (&$calls): void {
                if (++$calls === 4) {
                    throw new RuntimeException('a quarta captura falhou');
                }
            }) extends CaptureEvaluationSheet
            {

                public function __construct(BuildEvaluationSheet $builder, protected \Closure $onCapture)
                {
                    parent::__construct($builder);
                }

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
                    ($this->onCapture)();

                    return $export;
                }
            };
        });

        $this->withoutExceptionHandling();

        try {
            $this->save(2, $this->yearTitle(), '2027-06-16', ['consolidate_also' => true]);
            $this->fail('A falha devia propagar-se.');
        } catch (RuntimeException) {
            // esperado
        }

        $this->assertSame(0, $this->momentCount());
        $this->asTenant(fn () => $this->assertSame(0, EvaluationSheetExport::query()->count()));
    }

    #[Test]
    public function the_sheet_page_offers_the_companion_only_in_the_last_unit_and_only_while_missing(): void
    {
        $class = $this->class();
        $first = $this->period(1);
        $last = $this->period(2);
        $this->travelTo(Carbon::parse('2027-06-20 10:00:00'));

        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/pauta-avaliacao/{$first->ulid}")
            ->assertInertia(fn (Assert $page) => $page->where('saveDefaults.companion_titles', []));

        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/pauta-avaliacao/{$last->ulid}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('saveDefaults.companion_titles', [$this->finalTitle(2) => $this->yearTitle(), $this->yearTitle() => $this->finalTitle(2)]));

        $this->save(2, $this->yearTitle(), '2027-06-16')->assertRedirect();

        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/pauta-avaliacao/{$last->ulid}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('saveDefaults.companion_titles', [$this->yearTitle() => $this->finalTitle(2)])
                ->etc());
    }

    // ------------------------------------------ 5. Quadro Síntese

    #[Test]
    public function only_the_year_final_carries_the_synthesis_and_it_is_intact(): void
    {
        $this->travelTo(Carbon::parse('2027-06-20 10:00:00'));
        $this->save(2, $this->yearTitle(), '2027-06-16', ['consolidate_also' => true])->assertRedirect();

        $this->asTenant(function (): void {
            $periodFinal = AssessmentMoment::query()->where('kind', AssessmentMomentKind::PeriodFinal)->firstOrFail();
            $this->assertNull($periodFinal->synthesis);
            $this->assertNull($periodFinal->synthesis_hash);
            $this->assertFalse($periodFinal->hasSynthesis());

            $year = AssessmentMoment::query()->where('kind', AssessmentMomentKind::YearFinal)->firstOrFail();
            $this->assertTrue($year->hasSynthesis());
            $this->assertTrue($year->synthesisIsIntact());
            $this->assertSame(64, strlen($year->synthesis_hash));

            $document = $year->synthesis;
            $this->assertSame(CaptureYearSynthesis::VERSION, $document['version']);
            $this->assertSame(['1.º Semestre', '2.º Semestre'], array_column($document['units'], 'label'));
            $this->assertNotEmpty($document['students']);

            $carolina = collect($document['students'])->firstWhere('name', 'Carolina Nunes');
            $this->assertNotNull($carolina);
            $this->assertSame(['1.º Semestre', '2.º Semestre'], array_column($carolina['units'], 'label'));
            $this->assertArrayHasKey('value', $carolina);
            $this->assertArrayHasKey('proposal', $carolina);
            $this->assertArrayHasKey('decision', $carolina);
            $this->assertIsInt($carolina['enrollment_id']);
        });
    }

    #[Test]
    public function the_synthesis_is_immutable_once_created(): void
    {
        $this->travelTo(Carbon::parse('2027-06-20 10:00:00'));
        $this->save(2, $this->yearTitle(), '2027-06-16')->assertRedirect();

        $moment = $this->yearFinal();

        foreach (['synthesis' => ['version' => 9], 'synthesis_hash' => str_repeat('a', 64)] as $column => $value) {
            $fresh = $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()->findOrFail($moment->id));

            try {
                $this->asTenant(fn () => $fresh->forceFill([$column => $value])->save());
                $this->fail("A coluna {$column} devia ser imutável.");
            } catch (LogicException $exception) {
                $this->assertStringContainsString($column, $exception->getMessage());
            }
        }
    }

    #[Test]
    public function the_page_reads_the_frozen_document_after_the_live_data_changes(): void
    {
        $this->travelTo(Carbon::parse('2027-06-20 10:00:00'));
        $this->save(2, $this->yearTitle(), '2027-06-16')->assertRedirect();
        $moment = $this->yearFinal();
        $class = $this->class();

        $this->correctAScore();
        $this->asTenant(fn () => $this->period(1)->forceFill(['label' => 'Período renomeado'])->saveQuietly());

        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/momentos/{$moment->ulid}/avaliacao-continua")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('evaluation-sheets/MomentSynthesis')
                ->where('integrityFailure', null)
                ->where('moment.status', 'valid')
                ->where('moment.version', 1)
                ->where('synthesis.units.0.label', '1.º Semestre')
                ->where('synthesis.students', $moment->synthesis['students']));
    }

    #[Test]
    public function the_synthesis_page_refuses_a_foreign_class_and_a_stranger(): void
    {
        $this->travelTo(Carbon::parse('2027-06-20 10:00:00'));
        $this->save(2, $this->yearTitle(), '2027-06-16')->assertRedirect();
        $moment = $this->yearFinal();

        $otherClass = $this->asTenant(function (): SchoolClass {
            $original = SchoolClass::where('label', '7.º A')->firstOrFail();
            $class = SchoolClass::create([
                'academic_year_id' => $original->academic_year_id,
                'subject_id' => $original->subject_id,
                'grade_level' => $original->grade_level,
                'label' => '7.º B',
                'status' => 'preparation',
            ]);
            $class->teachers()->attach($this->teacher, ['role' => 'owner']);

            return $class;
        });

        // IDOR: o momento é da outra turma desta organização.
        $this->actingAs($this->teacher)->get("/classes/{$otherClass->ulid}/momentos/{$moment->ulid}/avaliacao-continua")->assertNotFound();

        $stranger = User::factory()->create();
        $this->actingAs($stranger)->get("/classes/{$this->class()->ulid}/momentos/{$moment->ulid}/avaliacao-continua")->assertNotFound();
    }

    #[Test]
    public function a_moment_without_synthesis_has_no_synthesis_page(): void
    {
        $this->travelTo(Carbon::parse('2027-06-20 10:00:00'));
        $this->save(2, $this->finalTitle(2), '2027-06-16')->assertRedirect();
        $moment = $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()->firstOrFail());

        $this->actingAs($this->teacher)->get("/classes/{$this->class()->ulid}/momentos/{$moment->ulid}/avaliacao-continua")->assertNotFound();
    }

    #[Test]
    public function a_tampered_synthesis_is_not_shown(): void
    {
        $this->travelTo(Carbon::parse('2027-06-20 10:00:00'));
        $this->save(2, $this->yearTitle(), '2027-06-16')->assertRedirect();
        $moment = $this->yearFinal();

        $tampered = $moment->synthesis;
        $tampered['students'][0]['name'] = 'Outro nome';
        DB::table('assessment_moments')->where('id', $moment->id)->update(['synthesis' => json_encode($tampered)]);

        $this->actingAs($this->teacher)->get("/classes/{$this->class()->ulid}/momentos/{$moment->ulid}/avaliacao-continua")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('synthesis', null)
                ->where('integrityFailure', fn ($message) => is_string($message) && $message !== ''));
    }

    #[Test]
    public function rectifying_a_year_final_captures_a_new_synthesis_and_keeps_the_old_one(): void
    {
        $this->travelTo(Carbon::parse('2027-06-20 10:00:00'));
        $this->save(2, $this->yearTitle(), '2027-06-16')->assertRedirect();
        $first = $this->yearFinal();

        $this->correctAScore();
        $class = $this->class();
        $this->actingAs($this->teacher)
            ->post("/classes/{$class->ulid}/momentos/{$first->ulid}/retificar", ['reason' => 'Corrigi uma pontuação do ano.'])
            ->assertSessionHasNoErrors();

        $second = $this->yearFinal();
        $this->assertSame(2, $second->version);
        $this->assertTrue($second->synthesisIsIntact());
        $this->assertNotSame($first->synthesis_hash, $second->synthesis_hash);

        $old = $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()->findOrFail($first->id));
        $this->assertSame($first->synthesis_hash, $old->synthesis_hash);
        $this->assertTrue($old->synthesisIsIntact());
        $this->assertSame(AssessmentMomentStatus::Superseded, $old->status);
    }

    #[Test]
    public function nothing_changed_still_refuses_a_year_final_rectification(): void
    {
        $this->travelTo(Carbon::parse('2027-06-20 10:00:00'));
        $this->save(2, $this->yearTitle(), '2027-06-16')->assertRedirect();
        $first = $this->yearFinal();
        $class = $this->class();

        $this->actingAs($this->teacher)
            ->post("/classes/{$class->ulid}/momentos/{$first->ulid}/retificar", ['reason' => 'Sem alterações nenhumas.'])
            ->assertSessionHasErrors('reason');

        $this->assertSame(1, $this->momentCount());
    }

    #[Test]
    public function a_synthesis_that_cannot_be_built_leaves_the_moment_without_it(): void
    {
        $this->travelTo(Carbon::parse('2027-06-20 10:00:00'));
        $this->app->bind(CaptureYearSynthesis::class, fn () => new class extends CaptureYearSynthesis
        {
            public function __construct() {}

            public function capture(SchoolClass $class): ?array
            {
                return null;
            }
        });

        $this->save(2, $this->yearTitle(), '2027-06-16')->assertRedirect();

        $moment = $this->yearFinal();
        $this->assertNull($moment->synthesis);
        $this->assertNull($moment->synthesis_hash);

        $this->actingAs($this->teacher)->get("/classes/{$this->class()->ulid}/pauta-avaliacao/historico")
            ->assertInertia(fn (Assert $page) => $page
                ->where('moments.0.versions.0.has_synthesis', false)
                ->etc());
    }

    #[Test]
    public function the_history_flags_a_moment_that_has_the_synthesis(): void
    {
        $this->travelTo(Carbon::parse('2027-06-20 10:00:00'));
        $this->save(2, $this->yearTitle(), '2027-06-16')->assertRedirect();

        $this->actingAs($this->teacher)->get("/classes/{$this->class()->ulid}/pauta-avaliacao/historico")
            ->assertInertia(fn (Assert $page) => $page
                ->where('moments.0.versions.0.has_synthesis', true)
                ->etc());
    }
}
