<?php

namespace Tests\Feature\Interventions;

use App\Models\AssessmentAdaptationException;
use App\Models\ClassificationScope;
use App\Models\Instrument;
use App\Models\Intervention;
use App\Models\Module;
use App\Models\OrganizationModuleOverride;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\ProfileVersionDomain;
use App\Models\ScaleLevel;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\StudentItemScore;
use App\Models\SubscriptionStatus;
use App\Models\TimetableActivitySession;
use App\Models\TimetableActivitySessionParticipant;
use App\Models\User;
use App\Services\Assessment\Advanced\BuildAssessmentTimeline;
use App\Services\Assessment\ProposeClassifications;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * E17, P3 e P5 — o antes e depois de uma medida que nasceu de uma leitura, e o que se mostra ao
 * lado de uma revisão.
 *
 * A turma é a «7.º A» da demonstração: um elemento a 15/10/2026 (1.º semestre) e outro a
 * 10/03/2027 (2.º semestre), ambos com o domínio da Escrita; o Filipe entra a 03/11/2026, por isso
 * não tem o primeiro. A medida começa a 01/12/2026.
 */
class MeasureComparisonTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        // O relógio acerta-se ANTES de criar os dados (senão ficam no futuro do relógio do teste).
        $this->travelTo(Carbon::parse('2027-03-20 10:00:00'));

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

    private function subscribe(string $plan): void
    {
        OrganizationSubscription::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $this->teacher->personalOrganization()->id],
            ['plan_id' => Plan::where('key', $plan)->firstOrFail()->id, 'status' => SubscriptionStatus::Active, 'starts_at' => Carbon::parse('2026-01-01 00:00:00'), 'ends_at' => null],
        );
        app(Entitlements::class)->flush();
    }

    private function disable(string $module): void
    {
        OrganizationModuleOverride::withoutGlobalScope('organization')->create([
            'organization_id' => $this->teacher->personalOrganization()->getKey(),
            'module_id' => Module::where('key', $module)->firstOrFail()->getKey(),
            'enabled' => false,
            'reason' => 'Teste de override.',
        ]);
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

    private function periodKey(): string
    {
        return $this->asTenant(fn (): string => 'period:'.$this->schoolClass()->academicYear->periods()->where('sequence', 1)->firstOrFail()->ulid);
    }

    /** O domínio da Escrita, que os dois elementos da demonstração avaliam. */
    private function writing(): string
    {
        return $this->asTenant(fn (): string => (string) DB::table('domains')->where('code', 'ESCRITA')->value('ulid'));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function measure(array $overrides = [], bool $anchored = true, ?string $domain = 'writing'): Intervention
    {
        $payload = array_merge([
            'target_type' => 'class',
            'enrollment_ids' => [],
            'intervention_types' => ['pedagogical_differentiation'],
            'domain_relation' => 'none',
            'description' => null,
            'started_on' => '2026-12-01',
            'available_for_reports' => true,
            'legal_framing' => 'none',
        ], $anchored ? ['reading_anchor' => ['leitura' => $this->periodKey(), 'criterio' => 'free_selection', 'dominio' => $domain === 'writing' ? $this->writing() : $domain]] : [], $overrides);

        $this->actingAs($this->teacher)->postJson('/classes/'.$this->classUlid().'/interventions', $payload)->assertRedirect();

        return $this->asTenant(fn () => Intervention::query()->latest('id')->firstOrFail());
    }

    private function comparison(Intervention $measure): TestResponse
    {
        return $this->actingAs($this->teacher)->getJson(route('interventions.comparison', $measure->ulid, false));
    }

    private function reviewContext(Intervention $measure): TestResponse
    {
        return $this->actingAs($this->teacher)->getJson(route('interventions.review-context', $measure->ulid, false));
    }

    /** @return array<string, mixed> */
    private function listed(): array
    {
        return $this->actingAs($this->teacher)->get('/classes/'.$this->classUlid().'/interventions')->assertOk()->viewData('page')['props']['interventions'][0];
    }

    private function element(string $appliedOn): Instrument
    {
        return $this->asTenant(fn () => Instrument::query()->where('class_id', $this->schoolClass()->getKey())->whereDate('applied_on', $appliedOn)->firstOrFail());
    }

    // ================================================================= os números

    #[Test]
    public function the_values_on_each_side_are_the_ones_the_engine_gives_for_those_elements(): void
    {
        $measure = $this->measure();
        $this->assertSame(route('interventions.comparison', $measure->ulid), $this->listed()['comparison_href']);

        $response = $this->comparison($measure)->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $response->assertJsonPath('state', 'ready')
            ->assertJsonPath('started_on', '2026-12-01')
            ->assertJsonCount(1, 'before.elements')
            ->assertJsonCount(1, 'after.elements')
            ->assertJsonPath('before.elements.0.applied_on', '2026-10-15')
            ->assertJsonPath('after.elements.0.applied_on', '2027-03-10')
            ->assertJsonPath('total_students', 6)
            ->assertJsonPath('note', 'Isto descreve as notas, não a causa.')
            ->assertJsonPath('notices', []);

        // Cada período da demonstração tem um só elemento: o antes é o 1.º e o depois o 2.º.
        $timeline = $this->asTenant(fn () => app(BuildAssessmentTimeline::class)->for($this->schoolClass()));
        $keys = array_values(array_map(fn (array $point): string => $point['key'], array_filter($timeline['points'], fn (array $point): bool => $point['kind'] === 'period')));
        $expected = fn (int $side): array => array_map(
            fn (array $student) => isset($student['cells'][$keys[$side]]['domains'][$this->writing()]['value']) ? round((float) $student['cells'][$keys[$side]]['domains'][$this->writing()]['value'], 4) : null,
            $timeline['students'],
        );
        $read = fn (string $side): array => array_map(fn (array $student) => $student[$side]['value'] === null ? null : round((float) $student[$side]['value'], 4), $response->json('students'));

        $this->assertSame($expected(0), $read('before'));
        $this->assertSame($expected(1), $read('after'));

        // O aluno que entrou depois do primeiro elemento é «sem dados», nunca zero, e conta-se à parte.
        $late = $response->json('students.5');
        $this->assertNull($late['before']['value']);
        $this->assertNull($late['movement']);
        $counts = ['with_both', 'only_before', 'only_after', 'without'];
        $this->assertSame(6, array_sum(array_map(fn (string $key): int => $response->json($key), $counts)));
        $this->assertSame($response->json('with_both'), array_sum($response->json('movements')));
    }

    #[Test]
    public function a_worse_result_is_shown_as_plainly_and_nothing_speaks_of_effect(): void
    {
        $measure = $this->measure();
        $after = $this->element('2027-03-10');
        $this->asTenant(fn () => StudentItemScore::query()->where('instrument_id', $after->getKey())->whereNotNull('points_earned')->update(['points_earned' => 0]));

        $response = $this->comparison($measure)->assertOk();

        $this->assertSame(0, $response->json('movements.up'));
        $this->assertGreaterThan(0, $response->json('movements.down'));
        $this->assertDoesNotMatchRegularExpression('/efic|efeito|resultou|funcion|melhorou|impacto/iu', (string) json_encode($response->json(), JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function the_overall_reading_is_not_compared_when_each_side_rests_on_other_domains(): void
    {
        $measure = $this->measure(domain: null);

        $response = $this->comparison($measure)->assertOk()->assertJsonPath('domain', null)->assertJsonPath('movements', null);

        $this->assertContains('domains_differ', array_column($response->json('notices'), 'code'));
    }

    // ================================================================= o que não se compara

    #[Test]
    public function weights_changed_since_the_reading_show_the_numbers_without_movement(): void
    {
        $measure = $this->measure();
        $this->asTenant(function (): void {
            $domain = ProfileVersionDomain::query()->where('assessment_profile_version_id', $this->schoolClass()->assessment_profile_version_id)->firstOrFail();
            DB::table($domain->getTable())->where('id', $domain->getKey())->update(['weight_percent' => (float) $domain->weight_percent - 1]);
        });

        $response = $this->comparison($measure)->assertOk()->assertJsonPath('movements', null);

        $this->assertContains('criteria_changed', array_column($response->json('notices'), 'code'));
        $this->assertNotContains('scale_changed', array_column($response->json('notices'), 'code'));
        $this->assertNotNull($response->json('students.0.before.value'));
    }

    #[Test]
    public function a_scale_changed_since_the_reading_is_said_and_no_movement_is_given(): void
    {
        $measure = $this->measure();
        $this->asTenant(function (): void {
            $level = ScaleLevel::query()->where('scale_id', $this->schoolClass()->profileVersion->scale_id)->firstOrFail();
            DB::table($level->getTable())->where('id', $level->getKey())->update(['label' => 'Outra menção']);
        });

        $response = $this->comparison($measure)->assertOk()->assertJsonPath('movements', null);

        $this->assertContains('scale_changed', array_column($response->json('notices'), 'code'));
    }

    #[Test]
    public function a_consolidated_moment_is_compared_with_the_criteria_it_froze(): void
    {
        [$classUlid, $periodUlid] = $this->asTenant(fn (): array => [$this->schoolClass()->ulid, $this->schoolClass()->academicYear->periods()->where('sequence', 1)->firstOrFail()->ulid]);
        $this->actingAs($this->teacher)->post("/classes/{$classUlid}/pauta-avaliacao/{$periodUlid}/guardar", [
            'moment_label' => 'Momento A', 'effective_at' => '2027-01-29', 'scope' => ClassificationScope::Period->value,
        ])->assertSessionHasNoErrors();
        $sheet = $this->asTenant(fn (): string => (string) DB::table('evaluation_sheet_exports')->where('moment_label', 'Momento A')->where('scope', 'period')->value('ulid'));

        $measure = $this->measure(['reading_anchor' => ['leitura' => 'moment:'.$sheet, 'criterio' => 'free_selection']]);

        $response = $this->comparison($measure)->assertOk()->assertJsonPath('state', 'ready');
        $this->assertNotContains('criteria_changed', array_column($response->json('notices'), 'code'));
        $this->assertNotContains('scale_changed', array_column($response->json('notices'), 'code'));
        $this->assertNotContains('group_changed', array_column($response->json('notices'), 'code'));
    }

    #[Test]
    public function a_group_that_changed_since_the_reading_is_said(): void
    {
        $ids = $this->enrollmentIds();
        $measure = $this->measure(['target_type' => 'group', 'enrollment_ids' => [$ids[0], $ids[1]]]);
        $this->assertNotContains('group_changed', array_column($this->comparison($measure)->json('notices'), 'code'));

        $this->asTenant(fn () => $measure->participants()->sync([$ids[0], $ids[2]]));

        $response = $this->comparison($measure)->assertOk()->assertJsonPath('total_students', 2);
        $this->assertContains('group_changed', array_column($response->json('notices'), 'code'));
    }

    // ================================================================= quem vê

    #[Test]
    public function a_measure_without_a_reading_has_no_comparison(): void
    {
        $measure = $this->measure(anchored: false);

        $this->assertNull($this->listed()['comparison_href']);
        $this->comparison($measure)->assertNotFound();
        $this->reviewContext($measure)->assertOk()->assertJsonPath('comparison', null);
    }

    #[Test]
    public function without_the_analysis_in_the_plan_there_is_no_comparison(): void
    {
        $measure = $this->measure();
        $this->subscribe('base');

        $this->assertNull($this->listed()['comparison_href']);
        // Como a página da Análise: o módulo recusa antes do controlador.
        $this->comparison($measure)->assertForbidden();
        $this->reviewContext($measure)->assertOk()->assertJsonPath('comparison', null);
    }

    #[Test]
    public function who_does_not_read_results_sees_none_of_them_through_here(): void
    {
        $measure = $this->measure();
        $this->exceptionFor($measure);
        $this->disable('instruments');

        $this->assertNull($this->listed()['comparison_href']);
        $this->comparison($measure)->assertNotFound();
        $this->reviewContext($measure)->assertOk()->assertJsonPath('comparison', null)->assertJsonPath('exceptions', []);
    }

    #[Test]
    public function who_does_not_teach_the_class_reaches_neither_reading(): void
    {
        $measure = $this->measure();
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->getJson(route('interventions.comparison', $measure->ulid, false))->assertNotFound();
        $this->actingAs($stranger)->getJson(route('interventions.review-context', $measure->ulid, false))->assertNotFound();
    }

    // ================================================================= ao lado da revisão

    #[Test]
    public function the_review_reads_the_comparison_the_exceptions_and_only_ones_own_sessions(): void
    {
        $measure = $this->measure();
        $this->exceptionFor($measure);
        $colleague = User::factory()->create();
        $this->linkedSession($measure, $this->teacher, '2027-01-12');
        $this->linkedSession($measure, $this->teacher, '2026-11-12'); // antes do início
        $this->linkedSession($measure, $colleague, '2027-01-13');

        $response = $this->reviewContext($measure)->assertOk();

        $response->assertJsonPath('comparison.state', 'ready')
            ->assertJsonCount(1, 'exceptions')
            ->assertJsonPath('exceptions.0.note', 'Sem tempo extra na sala')
            ->assertJsonCount(1, 'sessions')
            ->assertJsonPath('sessions.0.occurs_on', '2027-01-12')
            ->assertJsonCount(1, 'sessions.0.students');
        $this->assertStringNotContainsString('SUMARIO-PRIVADO', (string) $response->getContent());
        $this->assertStringNotContainsString('OBSERVACAO-PRIVADA', (string) $response->getContent());
    }

    #[Test]
    public function a_review_is_still_only_what_the_teacher_writes(): void
    {
        $measure = $this->measure();

        $this->actingAs($this->teacher)->post("/interventions/{$measure->ulid}/reviews", ['reviewed_on' => '2027-03-20'])->assertSessionHasNoErrors();

        $review = $this->asTenant(fn () => $measure->reviews()->firstOrFail());
        $this->assertNull($review->effectiveness);
        $this->assertNull($review->implementation);
        $this->assertNull($review->adequacy);
        $this->assertNull($review->decision);
        $this->assertNull($review->notes);
    }

    // ================================================================= custo

    #[Test]
    public function reading_the_comparison_costs_the_same_with_six_or_thirty_students(): void
    {
        $measure = $this->measure();
        $count = function () use ($measure): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->comparison($measure)->assertOk();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };
        $count(); // aquecimento das caches
        $small = $count();

        $this->asTenant(function (): void {
            $class = $this->schoolClass();
            $organization = $this->teacher->personalOrganization();

            for ($number = 7; $number <= 30; $number++) {
                $student = Student::factory()->recycle($organization)->create();
                StudentIdentity::create(['student_id' => $student->getKey(), 'organization_id' => $organization->getKey(), 'display_name' => "Aluno de Teste {$number}"]);
                $class->enrollments()->create(['student_id' => $student->getKey(), 'class_number' => $number, 'enrolled_on' => '2026-09-14', 'status' => 'active']);
            }
        });

        $this->assertSame($small, $count());
    }

    private function exceptionFor(Intervention $measure): void
    {
        $element = $this->element('2027-03-10');

        $this->asTenant(fn () => AssessmentAdaptationException::create([
            'instrument_id' => $element->getKey(), 'enrollment_id' => $this->enrollmentIds()[0], 'intervention_id' => $measure->getKey(),
            'adaptation_code' => 'extra_time', 'outcome' => 'not_applied', 'note' => 'Sem tempo extra na sala', 'lock_version' => 1,
            'created_by' => $this->teacher->getKey(), 'updated_by' => $this->teacher->getKey(),
        ]));
    }

    private function linkedSession(Intervention $measure, User $author, string $on): void
    {
        $studentId = $this->asTenant(fn (): int => (int) $this->schoolClass()->enrollments()->orderBy('class_number')->firstOrFail()->student_id);

        $this->asTenant(function () use ($measure, $author, $on, $studentId): void {
            $session = new TimetableActivitySession;
            $session->forceFill([
                'user_id' => $author->getKey(), 'activity_kind' => 'student_support', 'activity_title' => 'Apoio individual',
                'occurs_on' => $on, 'starts_at' => '08:00', 'ends_at' => '08:45', 'status' => 'done', 'has_participants' => true, 'summary' => 'SUMARIO-PRIVADO',
            ])->save();
            (new TimetableActivitySessionParticipant)->forceFill([
                'timetable_activity_session_id' => $session->getKey(), 'student_id' => $studentId, 'presence' => 'present', 'observation' => 'OBSERVACAO-PRIVADA',
            ])->save();
            $session->interventions()->attach($measure->getKey());
        });
    }
}
