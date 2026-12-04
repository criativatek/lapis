<?php

namespace Tests\Feature\Assessment\Moments;

use App\Models\AcademicPeriod;
use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentKind;
use App\Models\AssessmentMomentStatus;
use App\Models\ClassificationScope;
use App\Models\Domain;
use App\Models\EvaluationSheetExport;
use App\Models\FormalMomentState;
use App\Models\InstrumentType;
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
use App\Services\Assessment\ClassResultsCalculator;
use App\Services\Assessment\EvaluationSheetReadiness;
use App\Services\Assessment\Export\EvaluationSheetDocument;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\Moments\SuggestFormalMoments;
use App\Services\Assessment\ProposeClassifications;
use App\Services\Assessment\RecordScores;
use App\Support\Assessment\AssessmentCutoff;
use App\Support\Assessment\AssessmentInterval;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Momentos personalizados com intervalo de datas (E08, conclusão — decisão do
 * ponto 7 da issue #199).
 *
 * O calendário da demonstração: 1.º Semestre 14/09/2026–29/01/2027, 2.º Semestre
 * 01/02/2027–16/06/2027. A turma 7.º A tem um teste a 15/10/2026 e outro a
 * 10/03/2027; este ficheiro acrescenta um a 10/12/2026 (cotação baixa, para a
 * leitura circunscrita se distinguir da da unidade inteira).
 */
class CustomIntervalTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        // O relógio ANTES de qualquer dado.
        $this->travelTo(Carbon::parse('2027-04-01 10:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
        $this->addDecemberTest();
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

    private function class(): SchoolClass
    {
        return $this->asTenant(fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail());
    }

    private function period(int $sequence): AcademicPeriod
    {
        return $this->asTenant(fn (): AcademicPeriod => $this->class()->academicYear->periods()->where('sequence', $sequence)->firstOrFail());
    }

    /** Um teste a 10/12/2026 no 1.º semestre: 2 em 10 pontos para todos (20 %). */
    private function addDecemberTest(): void
    {
        $this->asTenant(function (): void {
            $class = SchoolClass::where('label', '7.º A')->firstOrFail();
            $domain = Domain::where('code', 'LEITURA')->firstOrFail();

            $instrument = app(InstrumentBuilder::class)->create($class, [
                'academic_period_id' => $class->academicYear->periods()->where('sequence', 1)->firstOrFail()->id,
                'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
                'title' => 'Ficha de dezembro',
                'applied_on' => '2026-12-10',
                'status' => 'in_correction',
                'counts_toward_classification' => true,
                'purpose' => 'summative',
                'total_points' => 10,
            ], [['code' => 'D1', 'label' => 'Ficha', 'points_possible' => 10, 'domains' => [['domain_id' => $domain->id, 'allocation_percent' => 100]]]]);

            $item = $instrument->items->first();
            $cells = $class->enrollments()->get()->map(fn ($enrollment): array => [
                'enrollment_id' => $enrollment->id,
                'instrument_item_id' => $item->id,
                'result_state' => 'assessed',
                'points_earned' => 2.0,
            ])->all();

            app(RecordScores::class)->save($instrument, $cells, $this->teacher);
        });
    }

    private function subscribe(string $plan): void
    {
        OrganizationSubscription::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $this->teacher->personalOrganization()->id],
            ['plan_id' => Plan::where('key', $plan)->firstOrFail()->id, 'status' => SubscriptionStatus::Active, 'starts_at' => Carbon::parse('2026-01-01 00:00:00'), 'ends_at' => null],
        );
        app(Entitlements::class)->flush();
    }

    /** @param  array<string, mixed>  $extra */
    private function saveInterval(string $from, string $to, string $label = 'Revisão de dezembro', array $extra = [], ?AcademicPeriod $open = null): TestResponse
    {
        $class = $this->class();
        $open ??= $this->period(1);

        return $this->actingAs($this->teacher)->post(
            "/classes/{$class->ulid}/pauta-avaliacao/{$open->ulid}/guardar",
            ['moment_label' => $label, 'interval_starts_on' => $from, 'interval_ends_on' => $to, ...$extra],
        );
    }

    private function moment(): AssessmentMoment
    {
        return $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()->orderByDesc('id')->with(['periodSheet', 'accumulatedSheet'])->firstOrFail());
    }

    /** O quantitativo global de uma aluna numa pauta guardada. */
    private function overall(EvaluationSheetExport $sheet, string $name = 'Ana Marques'): ?string
    {
        foreach ($sheet->payload['students'] as $student) {
            if ($student['name'] === $name) {
                return $student['overall']['normalized_value'];
            }
        }

        $this->fail("Sem {$name} na pauta.");
    }

    /** O que o motor diz da primeira aluna com este âmbito e este corte. */
    private function engine(AcademicPeriod $period, ClassificationScope $scope, ?AssessmentCutoff $cutoff, string $name = 'Ana Marques'): ?string
    {
        return $this->asTenant(function () use ($period, $scope, $cutoff, $name): ?string {
            foreach (app(ClassResultsCalculator::class)->forScope($this->class(), $period, $scope, cutoff: $cutoff) as $row) {
                if ($row['enrollment']->student->identity->display_name === $name) {
                    return $row['outcome']->normalizedValue;
                }
            }

            return null;
        });
    }

    // ------------------------------------------------------------- validação

    #[Test]
    public function the_dates_are_validated_next_to_their_fields(): void
    {
        // Só uma das datas.
        $this->saveInterval('2026-12-01', '', extra: [])->assertSessionHasErrors('interval_ends_on');
        $this->saveInterval('', '2026-12-20')->assertSessionHasErrors('interval_starts_on');

        // Invertidas.
        $this->saveInterval('2026-12-20', '2026-12-01')->assertSessionHasErrors('interval_starts_on');

        // Fora do ano letivo (14/09/2026–30/06/2027).
        $this->saveInterval('2026-08-01', '2026-12-01')->assertSessionHasErrors('interval_starts_on');
        $this->saveInterval('2026-12-01', '2027-07-15')->assertSessionHasErrors('interval_ends_on');

        // A data final não pode ser futura (hoje é 01/04/2027).
        $this->saveInterval('2027-03-01', '2027-04-02')->assertSessionHasErrors('interval_ends_on');

        // Sem o intervalo, a data de referência continua obrigatória.
        $this->actingAs($this->teacher)->post(
            "/classes/{$this->class()->ulid}/pauta-avaliacao/{$this->period(1)->ulid}/guardar",
            ['moment_label' => 'Sem datas'],
        )->assertSessionHasErrors('effective_at');

        $this->assertSame(0, $this->asTenant(fn (): int => AssessmentMoment::query()->count()));
        $this->assertSame(0, $this->asTenant(fn (): int => EvaluationSheetExport::query()->count()));
    }

    #[Test]
    public function the_reference_date_is_not_asked_twice_and_becomes_the_end_date(): void
    {
        $this->saveInterval('2026-12-01', '2026-12-20', extra: ['effective_at' => '2026-10-01'])->assertSessionHasNoErrors()->assertRedirect();

        $moment = $this->moment();
        $this->assertSame('2026-12-20', $moment->reference_date->toDateString());
        $this->assertSame('2026-12-20', $moment->periodSheet->effective_at->toDateString());
        $this->assertSame('2026-12-20', $moment->periodSheet->payload['moment']['effective_at']);
    }

    // ------------------------------------------- as duas leituras, pelo mesmo motor

    #[Test]
    public function the_circumscribed_reading_counts_only_the_elements_of_the_interval(): void
    {
        $this->saveInterval('2026-12-01', '2026-12-20')->assertSessionHasNoErrors();
        $december = $this->moment();

        $this->saveInterval('2026-10-01', '2026-10-31', 'Revisão de outubro')->assertSessionHasNoErrors();
        $october = $this->moment();

        $this->actingAs($this->teacher)->post(
            "/classes/{$this->class()->ulid}/pauta-avaliacao/{$this->period(1)->ulid}/guardar",
            ['moment_label' => 'Conselho de Turma', 'effective_at' => '2026-12-20'],
        )->assertSessionHasNoErrors();
        $wholeUnit = $this->moment();

        // Só a ficha de dezembro: 20 %. Só o teste de outubro: o que o motor diz com esse corte.
        $this->assertSame('20.00', number_format((float) $this->overall($december->periodSheet), 2, '.', ''));
        $this->assertSame(
            $this->engine($this->period(1), ClassificationScope::Period, AssessmentCutoff::between('2026-10-01', '2026-10-31')),
            $this->overall($october->periodSheet),
        );

        // E nenhuma das duas é a leitura da unidade inteira.
        $this->assertNotSame($this->overall($wholeUnit->periodSheet), $this->overall($december->periodSheet));
        $this->assertNotSame($this->overall($wholeUnit->periodSheet), $this->overall($october->periodSheet));
        $this->assertNotSame($this->overall($october->periodSheet), $this->overall($december->periodSheet));
    }

    #[Test]
    public function the_window_includes_both_ends_and_leaves_out_the_day_before_and_after(): void
    {
        // A ficha é a 10/12: o intervalo que termina a 9/12 ou começa a 11/12 não a conta.
        $this->saveInterval('2026-12-10', '2026-12-10', 'Só o dia')->assertSessionHasNoErrors();
        $this->assertSame('20.00', number_format((float) $this->overall($this->moment()->periodSheet), 2, '.', ''));

        $this->saveInterval('2026-12-11', '2026-12-20', 'Depois')->assertSessionHasNoErrors();
        $this->assertNull($this->overall($this->moment()->periodSheet));

        $this->saveInterval('2026-12-01', '2026-12-09', 'Antes')->assertSessionHasNoErrors();
        $this->assertNull($this->overall($this->moment()->periodSheet));
    }

    #[Test]
    public function the_accumulated_reading_goes_from_the_start_of_the_year_to_the_end_date_ignoring_later_elements(): void
    {
        // 10/12 → o teste de outubro e a ficha de dezembro; o de março (2.º semestre) fica de fora.
        $this->saveInterval('2026-12-01', '2026-12-10')->assertSessionHasNoErrors();
        $moment = $this->moment();

        $this->assertSame(ClassificationScope::Accumulated, $moment->accumulatedSheet->scope);
        $this->assertSame(
            $this->engine($this->period(1), ClassificationScope::Accumulated, AssessmentCutoff::on('2026-12-10')),
            $this->overall($moment->accumulatedSheet),
        );
        // Sem corte, a acumulada do 1.º semestre é a mesma (nada mais é posterior) — mas a do 2.º semestre muda.
        $this->assertNotSame(
            $this->engine($this->period(2), ClassificationScope::Accumulated, null),
            $this->overall($moment->accumulatedSheet),
        );
        $this->assertSame($this->period(1)->id, $moment->academic_period_id);
    }

    #[Test]
    public function an_interval_across_units_reads_with_the_accumulated_rules_limited_to_the_window(): void
    {
        // De 01/12/2026 a 15/03/2027: a ficha de dezembro (1.º sem.) e o teste de março (2.º sem.); o de outubro fica de fora.
        $this->saveInterval('2026-12-01', '2027-03-15', 'Revisão do meio do ano')->assertSessionHasNoErrors();
        $moment = $this->moment();

        $this->assertSame($this->period(2)->id, $moment->academic_period_id);
        $this->assertSame($this->period(2)->id, $moment->periodSheet->academic_period_id);
        $this->assertTrue($moment->periodSheet->payload['interval']['crosses_units']);
        $this->assertSame(
            $this->engine($this->period(2), ClassificationScope::Accumulated, AssessmentCutoff::between('2026-12-01', '2027-03-15')),
            $this->overall($moment->periodSheet),
        );
        // A leitura da unidade (2.º semestre) sozinha daria outra coisa: só conta o teste de março.
        $this->assertNotSame(
            $this->engine($this->period(2), ClassificationScope::Period, AssessmentCutoff::between('2026-12-01', '2027-03-15')),
            $this->overall($moment->periodSheet),
        );

        // A acumulada vai até à data final.
        $this->assertSame(
            $this->engine($this->period(2), ClassificationScope::Accumulated, AssessmentCutoff::on('2027-03-15')),
            $this->overall($moment->accumulatedSheet),
        );
    }

    #[Test]
    public function an_interval_inside_one_unit_does_not_flag_it_as_crossing_and_a_gap_date_belongs_to_the_last_started_unit(): void
    {
        $this->saveInterval('2026-12-01', '2026-12-20')->assertSessionHasNoErrors();
        $this->assertFalse($this->moment()->periodSheet->payload['interval']['crosses_units']);

        // 30/01/2027 cai entre as duas unidades: pertence ainda ao 1.º semestre.
        $this->saveInterval('2026-12-01', '2027-01-30', 'Até às férias')->assertSessionHasNoErrors();
        $this->assertSame($this->period(1)->id, $this->moment()->academic_period_id);
    }

    // ------------------------------------------ acompanhamento, não a pauta oficial

    #[Test]
    public function an_interval_reading_carries_no_classification_and_does_not_complain_about_it(): void
    {
        // Há uma classificação proposta para o semestre: a leitura por intervalo não a traz.
        $this->asTenant(fn () => app(ProposeClassifications::class)->forPeriod($this->class(), $this->period(1)));
        $this->saveInterval('2026-12-01', '2026-12-20')->assertSessionHasNoErrors();
        $moment = $this->moment();

        foreach ([$moment->periodSheet, $moment->accumulatedSheet] as $sheet) {
            foreach ($sheet->payload['students'] as $student) {
                $this->assertNull($student['classification']);

                foreach ($student['domains'] as $domain) {
                    $this->assertNull($domain['decided_scale_level_id']);
                }
            }

            foreach ($sheet->payload['warnings'] as $warning) {
                $this->assertStringNotContainsString('sem classificação registada', $warning);
                $this->assertStringNotContainsString('ainda não decidida', $warning);
            }
        }

        // O mesmo mundo, numa pauta da unidade, traz a classificação e os dois avisos habituais.
        $this->actingAs($this->teacher)->post(
            "/classes/{$this->class()->ulid}/pauta-avaliacao/{$this->period(1)->ulid}/guardar",
            ['moment_label' => 'Conselho de Turma', 'effective_at' => '2026-12-20'],
        );
        $unit = $this->moment();
        $this->assertNotNull(collect($unit->periodSheet->payload['students'])->firstWhere('name', 'Ana Marques')['classification']);
        $this->assertNotEmpty(collect($unit->periodSheet->payload['warnings'])->filter(fn (string $w): bool => str_contains($w, 'ainda não decidida')));
    }

    #[Test]
    public function the_coverage_warnings_stay(): void
    {
        // O intervalo de outubro não tem nada de Filipe (entrou a 03/11): a cobertura continua dita.
        $this->saveInterval('2026-10-01', '2026-10-31')->assertSessionHasNoErrors();

        $warnings = $this->moment()->periodSheet->payload['warnings'];
        $this->assertTrue(collect($warnings)->contains(fn (string $w): bool => str_contains($w, 'Filipe Andrade')));
    }

    #[Test]
    public function the_payload_says_the_interval_and_a_unit_sheet_keeps_its_old_shape(): void
    {
        $this->saveInterval('2026-12-01', '2026-12-20')->assertSessionHasNoErrors();
        $moment = $this->moment();

        $this->assertSame(CaptureEvaluationSheet::INTERVAL_VERSION, $moment->periodSheet->payload['version']);
        // O MySQL reordena as chaves de uma coluna JSON: comparam-se uma a uma, nunca o array inteiro.
        foreach (['starts_on' => '2026-12-01', 'ends_on' => '2026-12-20', 'reading' => 'circumscribed', 'crosses_units' => false] as $key => $value) {
            $this->assertSame($value, $moment->periodSheet->payload['interval'][$key]);
        }
        $this->assertCount(4, $moment->periodSheet->payload['interval']);
        $this->assertSame('accumulated', $moment->accumulatedSheet->payload['interval']['reading']);
        $this->assertSame('2026-12-01', $moment->periodSheet->interval_starts_on->toDateString());
        $this->assertSame('2026-12-20', $moment->periodSheet->interval_ends_on->toDateString());
        $this->assertTrue($moment->periodSheet->isIntact());

        $this->actingAs($this->teacher)->post(
            "/classes/{$this->class()->ulid}/pauta-avaliacao/{$this->period(1)->ulid}/guardar",
            ['moment_label' => 'Conselho de Turma', 'effective_at' => '2026-12-20'],
        );
        $unit = $this->moment();

        // A pauta da unidade continua exatamente como era: versão 3, sem a chave, sem colunas.
        $this->assertSame(CaptureEvaluationSheet::CURRENT_VERSION, $unit->periodSheet->payload['version']);
        $this->assertArrayNotHasKey('interval', $unit->periodSheet->payload);
        $this->assertNull($unit->periodSheet->interval_starts_on);
        $this->assertNull($unit->periodSheet->interval_ends_on);
    }

    #[Test]
    public function the_default_reading_of_the_builder_is_unchanged_by_the_new_parameters(): void
    {
        $same = $this->asTenant(function (): bool {
            $builder = app(BuildEvaluationSheet::class);
            $class = $this->class();
            $period = $this->period(1);

            return $builder->for($class, $period, ClassificationScope::Period)
                === $builder->for($class, $period, ClassificationScope::Period, cutoff: null, official: true);
        });

        $this->assertTrue($same);
    }

    // ----------------------------------------------------- o momento e o seu tipo

    #[Test]
    public function a_moment_with_an_interval_is_always_custom_even_with_a_structural_title(): void
    {
        [$class, $period] = [$this->class(), $this->period(1)];
        $structural = app(CaptureEvaluationSheet::class)->suggestedLabel($period, SheetMomentKind::Final);

        $this->saveInterval('2026-12-01', '2026-12-20', $structural)->assertSessionHasNoErrors();
        $moment = $this->moment();

        $this->assertSame(AssessmentMomentKind::Custom, $moment->kind);
        $this->assertSame($period->id, $moment->academic_period_id);
        $this->assertSame('2026-12-20', $moment->reference_date->toDateString());
        $this->assertSame('2026-12-01', $moment->interval_starts_on->toDateString());
        $this->assertSame('2026-12-20', $moment->interval_ends_on->toDateString());
        $this->assertSame(AssessmentMomentStatus::Valid, $moment->status);

        // E nunca conta como o momento formal da unidade.
        $formal = collect($this->asTenant(fn (): array => app(SuggestFormalMoments::class)->for($class, now())))
            ->firstWhere('key', 'period_final:'.$period->ulid);
        $this->assertNotSame(FormalMomentState::Consolidated->value, $formal['state']);
        $this->assertNull($formal['moment_ulid']);
    }

    #[Test]
    public function the_year_final_title_with_an_interval_is_not_a_year_final_and_never_companions(): void
    {
        $title = $this->asTenant(fn (): string => app(CaptureEvaluationSheet::class)->yearFinalTitle($this->class()->academicYear));

        $this->saveInterval('2027-03-01', '2027-03-15', $title, ['consolidate_also' => true], $this->period(2))->assertSessionHasNoErrors();

        $this->assertSame(1, $this->asTenant(fn (): int => AssessmentMoment::query()->count()));
        $this->assertSame(AssessmentMomentKind::Custom, $this->moment()->kind);
        $this->assertNull($this->moment()->synthesis);
    }

    #[Test]
    public function the_unit_is_the_one_holding_the_end_date_whatever_period_is_open(): void
    {
        $this->saveInterval('2027-03-01', '2027-03-15', 'Março', [], $this->period(1))->assertSessionHasNoErrors();

        $this->assertSame($this->period(2)->id, $this->moment()->academic_period_id);
    }

    // ------------------------------- nenhum leitor toma o intervalo pela pauta da unidade

    #[Test]
    public function the_class_synopsis_does_not_read_an_interval_sheet_as_the_unit_pauta(): void
    {
        $period = $this->period(1);
        $structural = app(CaptureEvaluationSheet::class)->suggestedLabel($period, SheetMomentKind::Final);
        $this->saveInterval('2026-12-01', '2026-12-20', $structural)->assertSessionHasNoErrors();

        $periods = $this->asTenant(fn () => $this->class()->academicYear->periods()->get());
        $snapshots = $this->asTenant(function () use ($periods): array {
            $service = app(BuildClassSynopsis::class);

            return (new ReflectionMethod($service, 'structuralSnapshots'))->invoke($service, $this->class(), $periods);
        });

        $this->assertSame([], $snapshots);

        // E o Quadro Síntese continua a dizer, de cada momento formal, que não há fotografia.
        $synopsis = $this->asTenant(fn (): array => app(BuildClassSynopsis::class)->for($this->class()));
        $this->assertSame([], array_values(array_filter($synopsis['moments'], fn (array $moment): bool => ($moment['snapshot'] ?? null) !== null)));
    }

    #[Test]
    public function the_timeline_has_no_point_for_an_interval_sheet(): void
    {
        $this->subscribe('pro');
        $this->saveInterval('2026-12-01', '2026-12-20')->assertSessionHasNoErrors();

        $kept = $this->asTenant(fn (): array => collect(app(BuildAssessmentTimeline::class)->for($this->class())['points'] ?? [])->where('kind', 'kept_moment')->all());

        $this->assertSame([], $kept);
    }

    #[Test]
    public function the_inovar_readiness_never_takes_an_interval_sheet_as_the_last_export(): void
    {
        $period = $this->period(1);
        $this->asTenant(fn () => app(CaptureEvaluationSheet::class)->capture(
            $this->class(),
            $period,
            ClassificationScope::Period,
            'Revisão',
            Carbon::parse('2026-12-20'),
            $this->teacher,
            adapter: 'inovar',
            interval: new AssessmentInterval('2026-12-01', '2026-12-20'),
        ));

        $last = $this->asTenant(function () use ($period): mixed {
            $service = app(EvaluationSheetReadiness::class);

            return (new ReflectionMethod($service, 'lastInovarExport'))->invoke($service, $this->class(), $period, ClassificationScope::Period);
        });

        $this->assertNull($last);
    }

    #[Test]
    public function the_unit_scope_leaves_the_interval_sheets_out_of_the_previous_pauta(): void
    {
        // O registo de utilização procura «a pauta anterior» por este scope: uma pauta de intervalo nunca é a da unidade.
        $this->actingAs($this->teacher)->post(
            "/classes/{$this->class()->ulid}/pauta-avaliacao/{$this->period(1)->ulid}/guardar",
            ['moment_label' => 'Conselho de Turma', 'effective_at' => '2026-12-20'],
        )->assertSessionHasNoErrors();
        $this->saveInterval('2026-12-01', '2026-12-20')->assertSessionHasNoErrors();

        $unitSheet = $this->asTenant(fn () => EvaluationSheetExport::query()->withoutCustomInterval()->orderByDesc('id')->firstOrFail());
        $intervalSheet = $this->asTenant(fn () => EvaluationSheetExport::query()->whereNotNull('interval_starts_on')->orderByDesc('id')->firstOrFail());

        $this->assertNull($unitSheet->interval_starts_on);
        $this->assertTrue($intervalSheet->hasCustomInterval());
        $this->assertSame(
            2,
            $this->asTenant(fn (): int => EvaluationSheetExport::query()->withoutCustomInterval()->count()),
        );
    }

    // ----------------------------------------------------- retificação e anulação

    #[Test]
    public function rectifying_reads_both_readings_again_with_the_same_interval_and_nothing_changed_is_refused(): void
    {
        $this->saveInterval('2026-12-01', '2026-12-20')->assertSessionHasNoErrors();
        $first = $this->moment();
        $class = $this->class();

        $this->actingAs($this->teacher)
            ->post("/classes/{$class->ulid}/momentos/{$first->ulid}/retificar", ['reason' => 'Nada mudou desde então.'])
            ->assertSessionHasErrors();
        $this->assertSame(1, $this->asTenant(fn (): int => AssessmentMoment::query()->count()));

        // Uma cotação corrigida a posteriori.
        $this->asTenant(fn () => StudentItemScore::query()
            ->whereHas('item.instrument', fn ($query) => $query->where('title', 'Ficha de dezembro'))
            ->orderBy('id')->firstOrFail()->update(['points_earned' => 9]));

        $this->actingAs($this->teacher)
            ->post("/classes/{$class->ulid}/momentos/{$first->ulid}/retificar", ['reason' => 'Corrigi uma cotação lançada.'])
            ->assertSessionHasNoErrors();

        $second = $this->moment();
        $this->assertSame(2, $second->version);
        $this->assertSame(AssessmentMomentKind::Custom, $second->kind);
        $this->assertSame('2026-12-01', $second->interval_starts_on->toDateString());
        $this->assertSame('2026-12-20', $second->interval_ends_on->toDateString());
        $this->assertSame('2026-12-20', $second->reference_date->toDateString());
        $this->assertSame(['starts_on' => '2026-12-01', 'ends_on' => '2026-12-20'], [
            'starts_on' => $second->periodSheet->interval_starts_on->toDateString(),
            'ends_on' => $second->periodSheet->interval_ends_on->toDateString(),
        ]);
        $this->assertSame('circumscribed', $second->periodSheet->payload['interval']['reading']);
        $this->assertSame('accumulated', $second->accumulatedSheet->payload['interval']['reading']);
        $this->assertNotSame($first->periodSheet->payload_hash, $second->periodSheet->payload_hash);
        $this->assertSame(AssessmentMomentStatus::Superseded, $this->asTenant(fn () => AssessmentMoment::query()->findOrFail($first->id))->status);
    }

    #[Test]
    public function an_interval_moment_can_be_annulled_and_then_stays_readable(): void
    {
        $this->saveInterval('2026-12-01', '2026-12-20')->assertSessionHasNoErrors();
        $moment = $this->moment();

        $this->actingAs($this->teacher)
            ->post("/classes/{$this->class()->ulid}/momentos/{$moment->ulid}/anular", ['reason' => 'Intervalo escolhido por engano.'])
            ->assertSessionHasNoErrors();

        $annulled = $this->moment();
        $this->assertSame(AssessmentMomentStatus::Annulled, $annulled->status);
        $this->assertTrue($annulled->periodSheet->isIntact());
        $this->assertTrue($annulled->periodSheet->hasCustomInterval());
    }

    // ---------------------------------------------- apresentação, ecrãs e documentos

    #[Test]
    public function the_presenter_says_the_interval_explicitly_and_writes_the_labels(): void
    {
        $this->saveInterval('2026-11-03', '2026-12-12')->assertSessionHasNoErrors();
        $moment = $this->moment();
        $class = $this->class();

        $history = $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/pauta-avaliacao/historico")->assertOk();
        $chain = $history->viewData('page')['props']['moments'][0]['versions'][0];

        $this->assertTrue($chain['has_custom_interval']);
        $this->assertSame('3 nov – 12 dez 2026', $chain['interval_label']);
        $this->assertSame('Leitura circunscrita ao intervalo', $chain['circumscribed_reading_label']);
        $this->assertSame('Leitura acumulada do ano (até 12 dez 2026)', $chain['accumulated_reading_label']);
        $this->assertSame('custom', $chain['kind']);
        $this->assertTrue($chain['readings'][0]['has_custom_interval']);
        $this->assertSame('Leitura circunscrita ao intervalo', $chain['readings'][0]['reading_label']);
        $this->assertSame('Leitura acumulada do ano (até 12 dez 2026)', $chain['readings'][1]['reading_label']);

        $banner = $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/pauta-avaliacao/historico/{$moment->accumulatedSheet->ulid}")->assertOk();
        $props = $banner->viewData('page')['props'];
        $this->assertTrue($props['moment']['has_custom_interval']);
        $this->assertSame('Leitura acumulada do ano (até 12 dez 2026)', $props['moment']['reading_label']);
        $this->assertSame('3 nov – 12 dez 2026', $props['entry']['interval_label']);
    }

    #[Test]
    public function a_unit_moment_says_there_is_no_interval_and_its_entries_keep_their_old_shape(): void
    {
        $this->actingAs($this->teacher)->post(
            "/classes/{$this->class()->ulid}/pauta-avaliacao/{$this->period(1)->ulid}/guardar",
            ['moment_label' => 'Conselho de Turma', 'effective_at' => '2026-12-20'],
        )->assertSessionHasNoErrors();

        $history = $this->actingAs($this->teacher)->get("/classes/{$this->class()->ulid}/pauta-avaliacao/historico")->assertOk();
        $version = $history->viewData('page')['props']['moments'][0]['versions'][0];

        $this->assertFalse($version['has_custom_interval']);
        $this->assertNull($version['interval_label']);
        $this->assertArrayNotHasKey('has_custom_interval', $version['readings'][0]);
        $this->assertSame('Leitura circunscrita ao período', $this->bannerReading($this->moment()->periodSheet));
    }

    private function bannerReading(EvaluationSheetExport $sheet): string
    {
        $response = $this->actingAs($this->teacher)->get("/classes/{$this->class()->ulid}/pauta-avaliacao/historico/{$sheet->ulid}")->assertOk();

        return $response->viewData('page')['props']['moment']['reading_label'];
    }

    #[Test]
    public function the_kept_document_identifies_the_interval_where_it_names_the_period(): void
    {
        $this->saveInterval('2026-11-03', '2026-12-12')->assertSessionHasNoErrors();
        $moment = $this->moment();

        $document = EvaluationSheetDocument::fromSnapshot($moment->periodSheet);
        $this->assertSame('Intervalo personalizado: 3 nov – 12 dez 2026 · Leitura circunscrita ao intervalo', $document->scopeLabel);

        $accumulated = EvaluationSheetDocument::fromSnapshot($moment->accumulatedSheet);
        $this->assertSame('Intervalo personalizado: 3 nov – 12 dez 2026 · Leitura acumulada do ano (até 12 dez 2026)', $accumulated->scopeLabel);

        $csv = $this->actingAs($this->teacher)->get("/classes/{$this->class()->ulid}/pauta-avaliacao/historico/{$moment->periodSheet->ulid}/csv")->assertOk();
        $this->assertStringContainsString('Intervalo personalizado: 3 nov – 12 dez 2026', $csv->getContent());
    }

    #[Test]
    public function the_pauta_offers_the_year_as_the_limits_of_the_interval(): void
    {
        $class = $this->class();

        $page = $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/pauta-avaliacao/{$this->period(1)->ulid}")->assertOk();
        $defaults = $page->viewData('page')['props']['saveDefaults'];

        $this->assertSame('2026-09-14', $defaults['year_starts_on']);
        $this->assertSame('2027-06-30', $defaults['year_ends_on']);
    }

    #[Test]
    public function an_interval_sheet_is_never_a_loose_entry_of_the_history(): void
    {
        $this->saveInterval('2026-12-01', '2026-12-20')->assertSessionHasNoErrors();

        $history = $this->actingAs($this->teacher)->get("/classes/{$this->class()->ulid}/pauta-avaliacao/historico")->assertOk();

        $this->assertSame([], $history->viewData('page')['props']['entries']);
        $this->assertCount(1, $history->viewData('page')['props']['moments']);
    }
}
