<?php

namespace Tests\Feature\Interventions;

use App\Models\AuditEvent;
use App\Models\Enrollment;
use App\Models\Intervention;
use App\Models\InterventionAdequacy;
use App\Models\InterventionDecision;
use App\Models\InterventionEffectiveness;
use App\Models\InterventionImplementation;
use App\Models\InterventionReview;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\Report;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Reporting\Source\StudentReportSource;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * D11: a revisão de uma medida distingue observação, implementação,
 * adequação e decisão fundamentada — tudo opcional e independente, e nada
 * automático. E o fim de vigência: uma indicação, nunca um estado.
 */
class ReviewDecisionAndValidityTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        // Dados criados com o relógio fixo, antes do avanço mais abaixo: com o relógio
        // real, o created_at ficaria no futuro quando a data real passasse a do avanço.
        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));

        $this->withoutVite();
        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);

        // O relógio antes de qualquer dado.
        $this->travelTo(Carbon::parse('2027-03-15 10:00:00'));

        $this->seed(EntitlementsSeeder::class);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }

    private function schoolClass(): SchoolClass
    {
        return $this->asTenant(fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail());
    }

    private function create(array $overrides = []): Intervention
    {
        $class = $this->schoolClass();
        $enrollment = $this->asTenant(fn (): Enrollment => Enrollment::query()->where('class_id', $class->getKey())->orderBy('class_number')->firstOrFail());

        $this->actingAs($this->teacher)
            ->from("/classes/{$class->ulid}/interventions")
            ->post("/classes/{$class->ulid}/interventions", [
                'target_type' => InterventionTargetType::Student->value,
                'enrollment_ids' => [$enrollment->getKey()],
                'intervention_type' => InterventionType::WritingOrganizationSupport->value,
                'domain_relation' => 'none',
                'started_on' => '2027-02-15',
                ...$overrides,
            ])->assertSessionHasNoErrors()->assertRedirect();

        return $this->asTenant(fn (): Intervention => Intervention::query()->latest('id')->firstOrFail());
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function review(Intervention $intervention, array $payload): TestResponse
    {
        return $this->actingAs($this->teacher)
            ->from('/interventions')
            ->post("/interventions/{$intervention->ulid}/reviews", ['reviewed_on' => '2027-03-15', ...$payload]);
    }

    /**
     * @return array<string, mixed>
     */
    private function props(): array
    {
        $props = [];

        $this->actingAs($this->teacher)
            ->get("/classes/{$this->schoolClass()->ulid}/interventions")
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$props): void {
                $page->component('interventions/Show');
                $props = $page->toArray()['props'];
            });

        return $props;
    }

    // ------------------------------------------------------------ D11: revisões

    #[Test]
    public function a_review_records_implementation_adequacy_and_a_grounded_decision(): void
    {
        $intervention = $this->create();

        $this->review($intervention, [
            'effectiveness' => InterventionEffectiveness::PartiallyEffective->value,
            'implementation' => InterventionImplementation::Partially->value,
            'adequacy' => InterventionAdequacy::PartlyAdequate->value,
            'decision' => InterventionDecision::Reinforce->value,
            'notes' => 'Reforçar a frequência das sessões.',
        ])->assertSessionHasNoErrors();

        $review = $this->asTenant(fn (): InterventionReview => InterventionReview::query()->firstOrFail());
        $this->assertSame(InterventionEffectiveness::PartiallyEffective, $review->effectiveness);
        $this->assertSame(InterventionImplementation::Partially, $review->implementation);
        $this->assertSame(InterventionAdequacy::PartlyAdequate, $review->adequacy);
        $this->assertSame(InterventionDecision::Reinforce, $review->decision);

        $row = $this->props()['interventions'][0]['reviews'][0];
        $this->assertSame('Parcialmente', $row['implementation_label']);
        $this->assertSame('Adequada em parte', $row['adequacy_label']);
        $this->assertSame('Reforçar', $row['decision_label']);
        $this->assertSame('Evolução parcial observada', $row['effectiveness_label']);
    }

    #[Test]
    public function the_three_new_elements_are_optional_and_a_quick_review_stays_quick(): void
    {
        $intervention = $this->create();

        $this->review($intervention, [])->assertSessionHasNoErrors();

        $review = $this->asTenant(fn (): InterventionReview => InterventionReview::query()->firstOrFail());
        // Ausência = «não avaliada», nunca um valor.
        $this->assertNull($review->effectiveness);
        $this->assertNull($review->implementation);
        $this->assertNull($review->adequacy);
        $this->assertNull($review->decision);

        $row = $this->props()['interventions'][0]['reviews'][0];
        $this->assertNull($row['implementation_label']);
        $this->assertNull($row['adequacy_label']);
        $this->assertNull($row['decision_label']);
    }

    #[Test]
    public function a_decision_other_than_keep_requires_the_grounds_in_the_note(): void
    {
        $intervention = $this->create();

        foreach ([InterventionDecision::Reformulate, InterventionDecision::Reinforce, InterventionDecision::Reduce, InterventionDecision::Cease, InterventionDecision::ProposeAnother] as $decision) {
            $this->review($intervention, ['decision' => $decision->value])->assertSessionHasErrors('notes');
            $this->review($intervention, ['decision' => $decision->value, 'notes' => '   '])->assertSessionHasErrors('notes');
        }

        $this->assertSame(0, $this->asTenant(fn (): int => InterventionReview::query()->count()));

        // «Manter» não exige fundamento.
        $this->review($intervention, ['decision' => InterventionDecision::Maintain->value])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->asTenant(fn (): int => InterventionReview::query()->count()));
    }

    #[Test]
    public function values_outside_the_closed_lists_are_refused(): void
    {
        $intervention = $this->create();

        $this->review($intervention, ['implementation' => 'perfeita'])->assertSessionHasErrors('implementation');
        $this->review($intervention, ['adequacy' => 'perfeita'])->assertSessionHasErrors('adequacy');
        $this->review($intervention, ['decision' => 'apagar'])->assertSessionHasErrors('decision');
    }

    #[Test]
    public function ceasing_is_a_record_and_never_changes_the_state_of_the_measure(): void
    {
        $intervention = $this->create();

        $this->review($intervention, ['decision' => InterventionDecision::Cease->value, 'notes' => 'Já não é necessária.'])
            ->assertSessionHasNoErrors();

        $fresh = $this->asTenant(fn (): Intervention => $intervention->fresh());
        $this->assertSame(InterventionStatus::New, $fresh->status);
        $this->assertNull($fresh->concluded_on);
    }

    #[Test]
    public function the_legacy_appraisal_stays_readable_but_is_not_offered_or_accepted_for_a_new_review(): void
    {
        $intervention = $this->create();

        // Uma revisão antiga, gravada quando «necessita de reformulação» existia.
        $this->asTenant(fn () => $intervention->reviews()->create([
            'reviewed_on' => '2027-03-01',
            'effectiveness' => InterventionEffectiveness::NeedsReformulation,
            'notes' => 'Revisão antiga.',
        ]));

        $props = $this->props();
        $old = $props['interventions'][0]['reviews'][0];
        $this->assertSame('needs_reformulation', $old['effectiveness']);
        $this->assertSame('Necessita de reformulação', $old['effectiveness_label']);
        $this->assertTrue($old['effectiveness_legacy']);

        $offered = array_column($props['effectivenessOptions'], 'value');
        $this->assertNotContains('needs_reformulation', $offered);
        $this->assertContains('effective', $offered);

        $this->review($intervention, ['effectiveness' => 'needs_reformulation'])->assertSessionHasErrors('effectiveness');

        // A apreciação vigente continua a ser a antiga: o valor guardado não foi reescrito.
        $this->assertSame(
            InterventionEffectiveness::NeedsReformulation,
            $this->asTenant(fn () => $intervention->fresh()->load('reviews')->currentEffectiveness()),
        );
    }

    #[Test]
    public function the_audit_trail_records_the_decision_but_never_the_note(): void
    {
        $intervention = $this->create();

        $this->review($intervention, [
            'decision' => InterventionDecision::Reduce->value,
            'implementation' => InterventionImplementation::AsPlanned->value,
            'notes' => 'Texto reservado sobre o aluno.',
        ]);

        $event = $this->asTenant(fn (): AuditEvent => AuditEvent::query()->where('event', 'intervention.followup_added')->firstOrFail());
        $encoded = json_encode($event->toArray(), JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('reduce', (string) $encoded);
        $this->assertStringNotContainsString('Texto reservado', (string) $encoded);
    }

    #[Test]
    public function the_decision_fields_work_on_a_measure_framed_in_the_2027_wording(): void
    {
        $this->travelTo(Carbon::parse('2027-03-15 10:00:00'));
        $intervention = $this->create([
            'started_on' => '2027-02-01',
            'expected_end_on' => '2027-06-30',
            'intervention_type' => InterventionType::TutorialSupport->value,
            'legal_framing' => 'manual',
            'support_measures' => [['code' => 'psychopedagogical_tutoring']],
        ]);
        $this->assertSame('pt-inclusive-education-2027', $intervention->legal_framework_code);

        $this->review($intervention, [
            'implementation' => InterventionImplementation::AsPlanned->value,
            'adequacy' => InterventionAdequacy::Adequate->value,
            'decision' => InterventionDecision::Maintain->value,
        ])->assertSessionHasNoErrors();

        $row = $this->props()['interventions'][0];
        $this->assertSame('Manter', $row['reviews'][0]['decision_label']);
        $this->assertSame('Como previsto', $row['reviews'][0]['implementation_label']);
        $this->assertSame('2027-06-30', $row['expected_end_on']);
        $this->assertFalse($row['validity_ended']);
    }

    // ------------------------------------------------------- fim de vigência

    #[Test]
    public function the_end_of_validity_is_written_by_the_forms_and_must_not_precede_the_start(): void
    {
        $class = $this->schoolClass();

        $intervention = $this->create(['expected_end_on' => '2027-06-30']);
        $this->assertSame('2027-06-30', $intervention->expected_end_on->toDateString());

        $this->actingAs($this->teacher)
            ->from("/classes/{$class->ulid}/interventions")
            ->post("/classes/{$class->ulid}/interventions", [
                'target_type' => 'class',
                'enrollment_ids' => [],
                'intervention_type' => InterventionType::WritingOrganizationSupport->value,
                'domain_relation' => 'none',
                'started_on' => '2027-02-15',
                'expected_end_on' => '2027-02-01',
            ])->assertSessionHasErrors('expected_end_on');

        $update = fn (?string $end) => $this->actingAs($this->teacher)->from('/interventions')->put("/interventions/{$intervention->ulid}", [
            'target_type' => 'student',
            'enrollment_ids' => $intervention->participants->pluck('id')->all(),
            'intervention_type' => InterventionType::WritingOrganizationSupport->value,
            'domain_relation' => 'none',
            'started_on' => '2027-02-15',
            'expected_end_on' => $end,
        ]);

        $this->asTenant(fn () => $intervention->load('participants'));
        $update('2027-02-01')->assertSessionHasErrors('expected_end_on');
        $update('2027-09-01')->assertSessionHasNoErrors();
        $this->assertSame('2027-09-01', $this->asTenant(fn () => $intervention->fresh()->expected_end_on->toDateString()));

        // Opcional: pode ser retirado.
        $update(null)->assertSessionHasNoErrors();
        $this->assertNull($this->asTenant(fn () => $intervention->fresh()->expected_end_on));
    }

    #[Test]
    public function a_measure_past_its_end_shows_the_cue_and_is_not_closed_automatically(): void
    {
        $intervention = $this->create(['expected_end_on' => '2027-03-10']);

        $row = $this->props()['interventions'][0];
        $this->assertTrue($row['validity_ended']);
        $this->assertTrue($row['needs_review']);
        $this->assertSame('2027-03-10', $row['expected_end_on']);
        $this->assertSame('new', $row['status']);
        $this->assertFalse($row['is_closed']);

        // Uma revisão depois do fim responde à indicação — e a medida segue aberta.
        $this->review($intervention, ['reviewed_on' => '2027-03-15'])->assertSessionHasNoErrors();

        $row = $this->props()['interventions'][0];
        $this->assertTrue($row['validity_ended']);
        $this->assertFalse($row['needs_review']);
        $this->assertSame('new', $row['status']);
    }

    #[Test]
    public function validation_messages_name_the_fields_in_portuguese(): void
    {
        $intervention = $this->create();
        $this->asTenant(fn () => $intervention->load('participants'));

        $this->actingAs($this->teacher)->from('/interventions')->put("/interventions/{$intervention->ulid}", [
            'target_type' => 'student',
            'enrollment_ids' => $intervention->participants->pluck('id')->all(),
            'intervention_type' => InterventionType::WritingOrganizationSupport->value,
            'domain_relation' => 'none',
            'started_on' => '2027-02-15',
            'expected_end_on' => '2027-02-01',
        ])->assertSessionHasErrors(['expected_end_on' => 'O campo vigência até tem de ser uma data igual ou posterior a data de início.']);

        $this->review($intervention, ['decision' => 'cease'])
            ->assertSessionHasErrors(['notes' => 'Escreva o fundamento da decisão «cessar».']);
    }

    #[Test]
    public function a_review_without_appraisal_reads_not_appraised_in_the_report_facts_and_stores_nothing(): void
    {
        $intervention = $this->create(['available_for_reports' => true]);

        $facts = function (): array {
            $report = new Report;
            $report->enrollment_id = $this->asTenant(fn () => Enrollment::query()->orderBy('class_number')->firstOrFail()->getKey());
            $report->academic_period_id = null;
            $method = new \ReflectionMethod(StudentReportSource::class, 'interventionFacts');

            return $this->asTenant(fn (): array => $method->invoke(app(StudentReportSource::class), $report, $this->schoolClass()));
        };

        $this->asTenant(fn () => $intervention->forceFill(['include_in_report' => true])->save());
        $this->assertNull($facts()['highlighted'][0]['appraisal'] ?? null);

        $this->review($intervention, ['notes' => 'Só observação.'])->assertSessionHasNoErrors();

        $this->assertSame('Não avaliada', $facts()['highlighted'][0]['appraisal']);
        $this->assertNull($this->asTenant(fn () => InterventionReview::query()->firstOrFail()->effectiveness));
    }

    #[Test]
    public function a_measure_still_within_its_validity_shows_no_cue(): void
    {
        $this->create(['expected_end_on' => '2027-06-30']);

        $row = $this->props()['interventions'][0];
        $this->assertFalse($row['validity_ended']);
        $this->assertFalse($row['needs_review']);
    }
}
