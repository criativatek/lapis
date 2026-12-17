<?php

namespace Tests\Feature\Interventions;

use App\Models\AssessmentMoment;
use App\Models\AuditEvent;
use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\Domain;
use App\Models\Enrollment;
use App\Models\EvaluationSheetExport;
use App\Models\Intervention;
use App\Models\InterventionReadingAnchor;
use App\Models\Module;
use App\Models\OrganizationModuleOverride;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\ReadingAnchorCriterion;
use App\Models\ReadingAnchorSource;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\StudentItemScore;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Assessment\Advanced\BuildAssessmentTimeline;
use App\Services\Assessment\ProposeClassifications;
use App\Services\EnrollmentHistory;
use App\Services\Interventions\ReadingAnchorPresenter;
use App\Support\Entitlements\Entitlements;
use App\Support\Hashing\CanonicalPayload;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * E17, P2 — a âncora de leitura: a medida que nasce de uma leitura de resultados guarda, de forma
 * imutável, o que se viu. Construída no servidor, facultativa, nunca a razão de a medida falhar.
 *
 * A turma é a «7.º A» da demonstração (seis alunos), com propostas de classificação nos períodos.
 */
class ReadingAnchorTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        // O relógio acerta-se ANTES de criar os dados (senão ficam no futuro do relógio do teste).
        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
        $this->subscribe('pro');

        $this->asTenant(function (): void {
            $class = $this->schoolClass();
            foreach ($class->academicYear->periods()->orderBy('sequence')->get() as $period) {
                app(ProposeClassifications::class)->forPeriod($class, $period);
            }
        });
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

    private function subscribe(string $plan, SubscriptionStatus $status = SubscriptionStatus::Active): void
    {
        OrganizationSubscription::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $this->teacher->personalOrganization()->id],
            ['plan_id' => Plan::where('key', $plan)->firstOrFail()->id, 'status' => $status, 'starts_at' => Carbon::parse('2026-01-01 00:00:00'), 'ends_at' => null],
        );
        app(Entitlements::class)->flush();
    }

    private function schoolClass(): SchoolClass
    {
        return SchoolClass::where('label', '7.º A')->with('profileVersion')->firstOrFail();
    }

    private function classUlid(): string
    {
        return $this->asTenant(fn (): string => $this->schoolClass()->ulid);
    }

    /** @return list<int> */
    private function enrollmentIds(): array
    {
        return $this->asTenant(fn (): array => $this->schoolClass()->enrollments()->orderBy('class_number')->pluck('id')->map(fn ($id): int => (int) $id)->all());
    }

    /** @return list<string> */
    private function enrollmentUlids(): array
    {
        return $this->asTenant(fn (): array => $this->schoolClass()->enrollments()->orderBy('class_number')->pluck('ulid')->all());
    }

    private function periodKey(int $sequence = 1): string
    {
        return $this->asTenant(fn (): string => 'period:'.$this->schoolClass()->academicYear->periods()->where('sequence', $sequence)->firstOrFail()->ulid);
    }

    private function domainUlid(): string
    {
        return $this->asTenant(function (): string {
            $timeline = app(BuildAssessmentTimeline::class)->for($this->schoolClass());

            return $timeline['domains'][0]['ulid'];
        });
    }

    /** Guarda a Pauta do 1.º período: cria o momento consolidado. */
    private function keep(string $label = 'Momento A'): string
    {
        [$classUlid, $periodUlid] = $this->asTenant(fn (): array => [$this->schoolClass()->ulid, $this->schoolClass()->academicYear->periods()->where('sequence', 1)->firstOrFail()->ulid]);

        $this->actingAs($this->teacher)->post("/classes/{$classUlid}/pauta-avaliacao/{$periodUlid}/guardar", [
            'moment_label' => $label, 'effective_at' => '2026-12-15', 'scope' => ClassificationScope::Period->value,
        ])->assertSessionHasNoErrors()->assertRedirect();

        return $this->asTenant(fn (): string => EvaluationSheetExport::query()->where('moment_label', $label)->where('scope', ClassificationScope::Period->value)->orderByDesc('id')->firstOrFail()->ulid);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function register(array $overrides = [], ?string $classUlid = null): TestResponse
    {
        $ids = $this->enrollmentIds();
        $payload = array_merge([
            'target_type' => 'group',
            'enrollment_ids' => [$ids[0], $ids[1]],
            'intervention_types' => ['pedagogical_differentiation'],
            'domain_relation' => 'none',
            'description' => null,
            'started_on' => '2026-12-15',
            'available_for_reports' => true,
            'legal_framing' => 'none',
        ], $overrides);

        return $this->actingAs($this->teacher)->postJson('/classes/'.($classUlid ?? $this->classUlid()).'/interventions', $payload);
    }

    /**
     * @param  array<string, mixed>  $anchor
     * @return array<string, mixed>
     */
    private function anchorRequest(string $reading, string $criterion = 'free_selection', ?string $domain = null, array $anchor = []): array
    {
        return ['reading_anchor' => ['leitura' => $reading, 'criterio' => $criterion, 'dominio' => $domain, ...$anchor]];
    }

    private function anchor(): ?InterventionReadingAnchor
    {
        return $this->asTenant(fn () => InterventionReadingAnchor::query()->latest('id')->first());
    }

    private function measureCount(): int
    {
        return $this->asTenant(fn (): int => Intervention::query()->count());
    }

    private function assertWarning(TestResponse $response): void
    {
        $response->assertRedirect()->assertSessionHas('inertia.flash_data', fn ($flash): bool => ($flash['toast']['type'] ?? null) === 'warning');
    }

    /** @return array<string, mixed> */
    private function presented(): array
    {
        $response = $this->actingAs($this->teacher)->get('/classes/'.$this->classUlid().'/interventions')->assertOk();

        return $response->viewData('page')['props']['interventions'][0]['reading_anchor'] ?? [];
    }

    // ================================================================= criar

    #[Test]
    public function a_measure_without_a_reading_is_created_exactly_as_before(): void
    {
        $this->register()->assertRedirect()->assertSessionHas('inertia.flash_data', fn ($flash): bool => ($flash['toast']['type'] ?? null) === 'success');

        $this->assertSame(1, $this->measureCount());
        $this->assertNull($this->anchor());
        $this->assertSame([], $this->presented());
    }

    #[Test]
    public function a_reading_of_a_live_period_keeps_only_the_values_of_the_measures_students(): void
    {
        $domain = $this->domainUlid();
        $this->register($this->anchorRequest($this->periodKey(), 'below_positive', $domain))->assertRedirect()
            ->assertSessionHas('inertia.flash_data', fn ($flash): bool => ($flash['toast']['type'] ?? null) === 'success');

        $anchor = $this->anchor();
        $this->assertNotNull($anchor);
        $this->assertSame(ReadingAnchorSource::Live, $anchor->source_kind);
        $this->assertNull($anchor->assessment_moment_id);
        $this->assertSame(ReadingAnchorCriterion::BelowPositive, $anchor->criterion);
        $this->assertSame('2026-12-15', $anchor->read_on->toDateString());
        $this->assertSame($this->asTenant(fn () => Domain::where('ulid', $domain)->value('id')), $anchor->domain_id);
        $this->assertSame([$this->enrollmentUlids()[0], $this->enrollmentUlids()[1]], array_column($anchor->student_values, 'enrollment_ulid'));
        $this->assertSame(['value', 'band_code', 'band_label'], array_values(array_diff(array_keys($anchor->student_values[0]), ['enrollment_ulid'])));
        $this->assertSame($this->periodKey(), $anchor->basis['point_key']);
        $this->assertSame(6, $anchor->basis['class_students']);
        $this->assertNotEmpty($anchor->basis['level_signature']);
        // Os valores não estão em claro na base de dados.
        $raw = (string) DB::table('intervention_reading_anchors')->value('student_values');
        $this->assertStringNotContainsString($this->enrollmentUlids()[0], $raw);
    }

    #[Test]
    public function a_reading_of_a_consolidated_moment_points_at_it_and_copies_nothing(): void
    {
        $sheet = $this->keep();

        $this->register($this->anchorRequest('moment:'.$sheet, 'at_or_above_positive'))->assertRedirect();

        $anchor = $this->anchor();
        $this->assertSame(ReadingAnchorSource::Moment, $anchor->source_kind);
        $this->assertNull($anchor->student_values);
        $this->assertNull($anchor->basis);
        $moment = $this->asTenant(fn () => AssessmentMoment::query()->findOrFail($anchor->assessment_moment_id));
        $this->assertSame($sheet, $this->asTenant(fn () => $moment->periodSheet->ulid));

        $presented = $this->presented();
        $this->assertSame('moment', $presented['source_kind']);
        $this->assertSame('Momento A', $presented['point_label']);
        $this->assertCount(2, $presented['values']);
    }

    #[Test]
    public function several_types_in_one_request_give_each_measure_its_anchor(): void
    {
        $this->register([...$this->anchorRequest($this->periodKey()), 'intervention_types' => ['pedagogical_differentiation', 'tutorial_support']])->assertRedirect();

        $this->assertSame(2, $this->asTenant(fn (): int => InterventionReadingAnchor::query()->count()));
        $this->assertSame(2, $this->asTenant(fn (): int => InterventionReadingAnchor::query()->distinct()->count('intervention_id')));
    }

    #[Test]
    public function a_class_wide_measure_keeps_every_active_student(): void
    {
        $this->register([...$this->anchorRequest($this->periodKey()), 'target_type' => 'class', 'enrollment_ids' => []])->assertRedirect();

        $this->assertCount(6, $this->anchor()->student_values);
    }

    // ================================================================= imutabilidade

    #[Test]
    public function changing_a_result_afterwards_does_not_change_the_anchor_and_the_model_refuses_updates(): void
    {
        $this->register($this->anchorRequest($this->periodKey()))->assertRedirect();
        $before = $this->anchor()->student_values;
        $presentedBefore = $this->presented()['values'];

        // O professor corrige pontuações depois: o período lido ao vivo muda, a âncora não.
        $live = fn (): array => $this->asTenant(fn (): array => app(BuildAssessmentTimeline::class)->for($this->schoolClass())['students']);
        $timelineBefore = $live();
        $this->asTenant(fn () => StudentItemScore::query()->whereIn('enrollment_id', $this->enrollmentIds())->whereNotNull('points_earned')->update(['points_earned' => 0]));
        $this->assertNotEquals($timelineBefore, $live(), 'o resultado de hoje mudou');

        $this->assertSame($before, $this->anchor()->student_values);
        $this->assertSame($presentedBefore, $this->presented()['values']);

        $this->expectException(LogicException::class);
        $this->asTenant(fn () => $this->anchor()->update(['criterion' => ReadingAnchorCriterion::BelowPositive]));
    }

    #[Test]
    public function a_decision_taken_afterwards_does_not_move_a_consolidated_moment(): void
    {
        $sheet = $this->keep();
        $this->register($this->anchorRequest('moment:'.$sheet))->assertRedirect();
        $before = $this->presented()['values'];

        $this->asTenant(fn () => Classification::query()->update(['final_value' => '1', 'override_reason' => 'x']));
        $this->asTenant(fn () => StudentItemScore::query()->whereNotNull('points_earned')->update(['points_earned' => 0]));

        $this->assertSame($before, $this->presented()['values']);
    }

    // ================================================================= recusar sem falhar

    #[Test]
    public function a_criterion_the_scale_does_not_support_leaves_the_measure_without_anchor_and_says_so(): void
    {
        $sheet = $this->keep();
        // Um momento guardado sem a escala: não se sabe onde ficava a linha, e não se empresta a de hoje.
        $this->rewrite($sheet, function (array $payload): array {
            unset($payload['scale']);

            return $payload;
        });

        $this->assertWarning($this->register($this->anchorRequest('moment:'.$sheet, 'below_positive')));
        $this->assertSame(1, $this->measureCount());
        $this->assertNull($this->anchor());

        $this->register($this->anchorRequest('moment:'.$sheet, 'free_selection'))->assertRedirect();
        $this->assertNotNull($this->anchor());
    }

    #[Test]
    public function a_reading_that_no_longer_reproduces_leaves_the_measure_without_anchor_and_says_so(): void
    {
        foreach (['period:'.str_repeat('0', 26), 'moment:'.str_repeat('0', 26)] as $reading) {
            $this->assertWarning($this->register($this->anchorRequest($reading)));
        }
        $this->assertWarning($this->register($this->anchorRequest($this->periodKey(), 'free_selection', str_repeat('0', 26))));

        $this->assertSame(3, $this->measureCount());
        $this->assertNull($this->anchor());
    }

    #[Test]
    public function a_malformed_request_is_refused_and_nothing_is_created(): void
    {
        $this->register($this->anchorRequest('qualquer'))->assertUnprocessable()->assertJsonValidationErrors('reading_anchor.leitura');
        $this->register($this->anchorRequest($this->periodKey(), 'inventado'))->assertUnprocessable()->assertJsonValidationErrors('reading_anchor.criterio');

        $this->assertSame(0, $this->measureCount());
    }

    #[Test]
    public function values_sent_by_the_client_are_ignored(): void
    {
        $this->register($this->anchorRequest($this->periodKey(), anchor: ['student_values' => [['enrollment_ulid' => $this->enrollmentUlids()[0], 'value' => '999']], 'source_kind' => 'moment']))->assertRedirect();

        $anchor = $this->anchor();
        $this->assertSame(ReadingAnchorSource::Live, $anchor->source_kind);
        $this->assertNotContains('999', array_column($anchor->student_values, 'value'));
    }

    #[Test]
    public function students_of_another_class_are_refused_and_no_anchor_is_created(): void
    {
        $other = $this->asTenant(function (): int {
            $class = $this->schoolClass();
            $otherClass = SchoolClass::create(['academic_year_id' => $class->academic_year_id, 'subject_id' => $class->subject_id, 'label' => '7.º Z', 'grade_level' => '7.º', 'status' => 'active']);
            $organization = $this->teacher->personalOrganization();
            $student = Student::factory()->recycle($organization)->create();

            return Enrollment::factory()->recycle($organization)->create(['class_id' => $otherClass->getKey(), 'student_id' => $student->getKey(), 'class_number' => 1, 'enrolled_on' => '2026-09-14'])->getKey();
        });

        $this->register([...$this->anchorRequest($this->periodKey()), 'enrollment_ids' => [$this->enrollmentIds()[0], $other]])
            ->assertUnprocessable()->assertJsonValidationErrors('enrollment_ids');

        $this->assertSame(0, $this->measureCount());
        $this->assertNull($this->anchor());
    }

    // ================================================================= planos e permissões

    #[Test]
    public function a_base_organization_creates_the_measure_without_anchor(): void
    {
        $period = $this->periodKey();
        $this->subscribe('base');

        $this->assertWarning($this->register($this->anchorRequest($period)));
        $this->assertSame(1, $this->measureCount());
        $this->assertNull($this->anchor());
    }

    #[Test]
    public function who_does_not_read_results_sees_the_origin_but_no_values(): void
    {
        $this->register($this->anchorRequest($this->periodKey()))->assertRedirect();

        OrganizationModuleOverride::withoutGlobalScope('organization')->create([
            'organization_id' => $this->teacher->personalOrganization()->getKey(),
            'module_id' => Module::where('key', 'instruments')->firstOrFail()->getKey(),
            'enabled' => false,
            'reason' => 'Teste de override.',
        ]);
        app(Entitlements::class)->flush();

        $presented = $this->presented();
        $this->assertFalse($presented['reads_values']);
        $this->assertNull($presented['values']);
        $this->assertSame('live', $presented['source_kind']);
        $this->assertSame('2026-12-15', $presented['read_on']);
        $this->assertSame('free_selection', $presented['criterion']);
    }

    #[Test]
    public function who_does_not_teach_the_class_neither_creates_nor_reads(): void
    {
        $this->register($this->anchorRequest($this->periodKey()))->assertRedirect();
        $classUlid = $this->classUlid();
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->get("/classes/{$classUlid}/interventions")->assertNotFound();
        $this->actingAs($stranger)->postJson("/classes/{$classUlid}/interventions", ['reading_anchor' => ['leitura' => $this->periodKey(), 'criterio' => 'free_selection']])->assertNotFound();
        $this->assertSame(1, $this->measureCount());
    }

    // ================================================================= o contrato da página

    #[Test]
    public function the_payload_of_the_measure_has_its_contract(): void
    {
        $this->register($this->anchorRequest($this->periodKey(), 'free_selection', $this->domainUlid()))->assertRedirect();

        $presented = $this->presented();

        $this->assertSame(
            ['source_kind', 'source_label', 'point_label', 'moment_reference_date', 'read_on', 'domain', 'criterion', 'criterion_label', 'reads_values', 'values', 'warning'],
            array_keys($presented),
        );
        $this->assertSame(ReadingAnchorPresenter::WARNING, $presented['warning']);
        $this->assertNotEmpty($presented['domain']);
        $this->assertSame([$this->enrollmentIds()[0], $this->enrollmentIds()[1]], array_column($presented['values'], 'enrollment_id'));
        $this->assertSame(['enrollment_id', 'has_value', 'value', 'band_label'], array_keys($presented['values'][0]));
    }

    #[Test]
    public function the_analysis_page_carries_the_students_of_a_domain_and_the_criteria(): void
    {
        $domain = $this->domainUlid();

        $this->actingAs($this->teacher)->get('/classes/'.$this->classUlid().'/analise-avaliacao?dominio_leitura='.$domain)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('studentReading.state', 'ready')
                ->where('studentReading.domain.ulid', $domain)
                ->where('studentReading.denominator', 6)
                ->has('studentReading.students', 6)
                ->has('studentReading.criteria.below_positive')
                ->has('studentReading.criteria.persistent_below_positive')
                ->has('studentReading.criteria.at_or_above_positive')
                ->has('studentReading.criteria.free_selection'));
    }

    #[Test]
    public function the_form_opens_prefilled_from_a_reading_as_a_group_strategy_without_legal_framing(): void
    {
        $ulids = $this->enrollmentUlids();
        $domain = $this->domainUlid();
        $query = http_build_query(['alunos' => [$ulids[0], $ulids[1], str_repeat('0', 26)], 'leitura' => $this->periodKey(), 'criterio' => 'below_positive', 'dominio_leitura' => $domain]);
        $url = '/classes/'.$this->classUlid().'/interventions?'.$query;

        $this->actingAs($this->teacher)->get($url)->assertOk()->assertInertia(fn ($page) => $page
            ->where('prefill.target_type', 'group')
            ->where('prefill.enrollment_ids', [$this->enrollmentIds()[0], $this->enrollmentIds()[1]])
            ->where('prefill.legal_framing', 'none')
            ->where('prefill.domain_relation', 'specific')
            ->where('prefill.reading_anchor.leitura', $this->periodKey())
            ->where('prefill.reading_anchor.criterio', 'below_positive')
            ->where('prefill.reading_anchor.dominio', $domain)
            ->where('prefill.reading_summary.criterion_label', 'Abaixo do nível positivo')
            ->where('prefill.reading_summary.date', '2026-12-15')
            ->whereNot('prefill.reading_summary.source', null)
            ->whereNot('prefill.reading_summary.domain', null));

        $this->subscribe('base');
        $this->actingAs($this->teacher)->get($url)->assertOk()->assertInertia(fn ($page) => $page
            ->where('prefill.target_type', 'group')
            ->where('prefill.legal_framing', null)
            ->where('prefill.reading_anchor', null)
            ->where('prefill.reading_summary', null));
    }

    // ================================================================= auditoria, eliminação, custo

    #[Test]
    public function the_audit_trail_carries_ids_and_counts_never_values(): void
    {
        $sheet = $this->keep();
        $this->register($this->anchorRequest($this->periodKey()))->assertRedirect();
        $this->register($this->anchorRequest('moment:'.$sheet))->assertRedirect();

        $events = AuditEvent::query()->withoutGlobalScopes()->where('event', 'intervention.created')->orderBy('id')->get();
        $this->assertCount(2, $events);
        // A coluna JSON do MySQL reordena as chaves: o conjunto é o contrato, não a ordem.
        $this->assertEqualsCanonicalizing(['source_kind', 'criterion', 'assessment_moment_id', 'domain_id', 'students'], array_keys($events[0]->properties['reading_anchor']));
        $this->assertSame(2, $events[0]->properties['reading_anchor']['students']);
        $this->assertNull($events[1]->properties['reading_anchor']['students']);
        $this->assertStringNotContainsString($this->enrollmentUlids()[0], (string) json_encode($events->pluck('properties')));
    }

    #[Test]
    public function the_anchor_follows_the_measures_soft_delete_and_a_student_with_a_measure_stays_in_the_class(): void
    {
        $this->register($this->anchorRequest($this->periodKey()))->assertRedirect();
        $measure = $this->asTenant(fn () => Intervention::query()->firstOrFail());

        $this->assertContains('estratégias e medidas', $this->asTenant(fn () => app(EnrollmentHistory::class)->blocking(Enrollment::findOrFail($this->enrollmentIds()[0]))));

        $this->actingAs($this->teacher)->delete("/interventions/{$measure->ulid}")->assertRedirect();

        $this->assertSame(0, $this->measureCount());
        $this->assertSame(1, $this->asTenant(fn (): int => InterventionReadingAnchor::query()->count()), 'a âncora fica com a medida eliminada logicamente');
        $this->actingAs($this->teacher)->get('/classes/'.$this->classUlid().'/interventions')->assertOk()
            ->assertInertia(fn ($page) => $page->has('interventions', 0));
    }

    #[Test]
    public function creating_and_reading_an_anchored_measure_cost_the_same_with_six_or_thirty_students(): void
    {
        $sheet = $this->keep();
        $create = function (string $reading): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->register([...$this->anchorRequest($reading), 'target_type' => 'class', 'enrollment_ids' => []])->assertRedirect();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };
        $read = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->teacher)->get('/classes/'.$this->classUlid().'/interventions')->assertOk();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        $create($this->periodKey()); // aquecimento das caches
        $read();
        $period = $this->periodKey();
        $createLive = $create($period);
        $createMoment = $create('moment:'.$sheet);
        $readSmall = $read();

        $this->enrolUpTo(30);

        $this->assertSame($createLive, $create($period), 'criar com leitura ao vivo cresce com a turma');
        $this->assertSame($createMoment, $create('moment:'.$sheet), 'criar com momento cresce com a turma');
        $this->assertSame($readSmall, $read(), 'ler a lista cresce com a turma');
    }

    private function enrolUpTo(int $total): void
    {
        $this->asTenant(function () use ($total): void {
            $class = $this->schoolClass();
            $organization = $this->teacher->personalOrganization();
            $existing = Enrollment::query()->where('class_id', $class->getKey())->count();

            for ($number = $existing + 1; $number <= $total; $number++) {
                $student = Student::factory()->recycle($organization)->create();
                StudentIdentity::create(['student_id' => $student->getKey(), 'organization_id' => $organization->getKey(), 'display_name' => "Aluno de Teste {$number}"]);
                Enrollment::factory()->recycle($organization)->create([
                    'class_id' => $class->getKey(), 'student_id' => $student->getKey(), 'class_number' => $number, 'enrolled_on' => '2026-09-14',
                ]);
            }
        });
    }

    private function rewrite(string $exportUlid, callable $change): void
    {
        $this->asTenant(function () use ($exportUlid, $change): void {
            $export = EvaluationSheetExport::where('ulid', $exportUlid)->firstOrFail();
            $payload = $change($export->payload);

            DB::table('evaluation_sheet_exports')->where('id', $export->id)->update([
                'payload' => json_encode($payload),
                'payload_hash' => CanonicalPayload::hash($payload),
            ]);
        });
    }
}
