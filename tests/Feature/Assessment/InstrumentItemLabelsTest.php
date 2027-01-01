<?php

namespace Tests\Feature\Assessment;

use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\AuditEvent;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\InstrumentType;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\Subject;
use App\Models\User;
use App\Services\Assessment\InstrumentBuilder;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class InstrumentItemLabelsTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->organization = $this->user->personalOrganization();
    }

    protected function inTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->organization, $callback);
    }

    protected function scenario(?Organization $organization = null, ?User $teacher = null): Instrument
    {
        $org = $organization ?? $this->organization;
        $year = AcademicYear::factory()->recycle($org)->create();
        $period = AcademicPeriod::factory()->recycle($org)->for($year)->create();
        $subject = Subject::factory()->recycle($org)->create();
        $class = SchoolClass::factory()->recycle($org)->create([
            'academic_year_id' => $year->id,
            'subject_id' => $subject->id,
        ]);
        $class->teachers()->attach($teacher ?? $this->user, ['role' => 'owner']);

        return app(InstrumentBuilder::class)->create($class, [
            'academic_period_id' => $period->id,
            'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
            'title' => 'Teste',
            'applied_on' => '2026-10-15',
            'status' => 'prepared',
            'counts_toward_classification' => true,
            'purpose' => 'summative',
            'total_points' => 100,
        ], [
            ['code' => 'Q1', 'points_possible' => 50],
            ['code' => 'Q2', 'points_possible' => 50],
        ]);
    }

    #[Test]
    public function it_saves_trimmed_labels_and_turns_blank_ones_into_null(): void
    {
        $this->inTenant(function (): void {
            $instrument = $this->scenario();
            [$q1, $q2] = $instrument->items()->orderBy('id')->get()->all();
            $q2->update(['label' => 'Antigo']);

            $this->actingAs($this->user)
                ->put("/instruments/{$instrument->ulid}/items/labels", [
                    'labels' => [$q1->id => '  Texto narrativo  ', $q2->id => '   '],
                ])
                ->assertRedirect();

            $this->assertSame('Texto narrativo', $q1->fresh()->label);
            $this->assertNull($q2->fresh()->label);
            $this->assertSame(1, AuditEvent::where('event', 'instrument.item_labels_updated')->count());
        });
    }

    #[Test]
    public function an_unchanged_label_is_not_audited(): void
    {
        $this->inTenant(function (): void {
            $instrument = $this->scenario();
            $q1 = $instrument->items()->orderBy('id')->firstOrFail();
            $q1->update(['label' => 'Inferências']);

            $this->actingAs($this->user)
                ->put("/instruments/{$instrument->ulid}/items/labels", ['labels' => [$q1->id => 'Inferências']])
                ->assertRedirect();

            $this->assertSame(0, AuditEvent::where('event', 'instrument.item_labels_updated')->count());
        });
    }

    #[Test]
    public function an_item_of_another_instrument_is_refused(): void
    {
        $this->inTenant(function (): void {
            $instrument = $this->scenario();
            $foreign = $this->scenario()->items()->firstOrFail();

            $this->actingAs($this->user)
                ->put("/instruments/{$instrument->ulid}/items/labels", ['labels' => [$foreign->id => 'Intruso']])
                ->assertStatus(422);

            $this->assertNull($foreign->fresh()->label);
        });
    }

    #[Test]
    public function an_overlong_label_is_a_validation_error(): void
    {
        $this->inTenant(function (): void {
            $instrument = $this->scenario();
            $q1 = $instrument->items()->orderBy('id')->firstOrFail();

            $this->actingAs($this->user)
                ->put("/instruments/{$instrument->ulid}/items/labels", ['labels' => [$q1->id => str_repeat('a', 501)]])
                ->assertSessionHasErrors();
        });
    }

    #[Test]
    public function it_works_on_a_completed_correction_without_touching_the_scores(): void
    {
        $this->inTenant(function (): void {
            $instrument = $this->scenario();
            $instrument->forceFill(['status' => 'completed'])->save();
            $q1 = $instrument->items()->orderBy('id')->firstOrFail();
            $scoresBefore = StudentItemScore::withoutGlobalScopes()->count();

            $this->actingAs($this->user)
                ->put("/instruments/{$instrument->ulid}/items/labels", ['labels' => [$q1->id => 'Texto narrativo']])
                ->assertRedirect();

            $this->assertSame('Texto narrativo', $q1->fresh()->label);
            $this->assertSame($scoresBefore, StudentItemScore::withoutGlobalScopes()->count());
            $this->assertSame('completed', $instrument->fresh()->status->value);
        });
    }

    #[Test]
    public function a_cancelled_instrument_refuses_it(): void
    {
        $this->inTenant(function (): void {
            $instrument = $this->scenario();
            $q1 = $instrument->items()->orderBy('id')->firstOrFail();
            $this->actingAs($this->user)->post("/instruments/{$instrument->ulid}/cancel", ['reason' => 'Anulado.']);

            $this->actingAs($this->user)
                ->put("/instruments/{$instrument->ulid}/items/labels", ['labels' => [$q1->id => 'x']])
                ->assertForbidden();

            $this->assertNull($q1->fresh()->label);
        });
    }

    #[Test]
    public function a_colleague_who_does_not_teach_the_class_is_forbidden(): void
    {
        $instrument = $this->inTenant(fn () => $this->scenario());
        $q1 = $this->inTenant(fn () => $instrument->items()->orderBy('id')->firstOrFail());
        $colleague = User::factory()->create();
        $this->organization->members()->attach($colleague, ['joined_at' => now()]);

        $this->withSession(['organization_id' => $this->organization->id])
            ->actingAs($colleague)
            ->put("/instruments/{$instrument->ulid}/items/labels", ['labels' => [$q1->id => 'x']])
            ->assertForbidden();

        $this->assertNull($this->inTenant(fn () => $q1->fresh()->label));
    }

    #[Test]
    public function the_grid_returns_the_saved_label(): void
    {
        $this->inTenant(function (): void {
            $instrument = $this->scenario();
            $q1 = $instrument->items()->orderBy('id')->firstOrFail();

            $this->actingAs($this->user)
                ->put("/instruments/{$instrument->ulid}/items/labels", ['labels' => [$q1->id => 'Inferências']]);

            $this->actingAs($this->user)->get("/instruments/{$instrument->ulid}")
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('items.0.label', 'Inferências')
                    ->where('items.1.label', null));
        });
    }

    /**
     * Segundo elemento na MESMA turma do primeiro.
     *
     * @param  list<array{code: string, points_possible: int}>  $items
     */
    protected function secondInstrumentInSameClass(Instrument $instrument, array $items = [['code' => 'A1', 'points_possible' => 100]], int $totalPoints = 100): Instrument
    {
        return app(InstrumentBuilder::class)->create($instrument->schoolClass, [
            'academic_period_id' => $instrument->academic_period_id,
            'instrument_type_id' => $instrument->instrument_type_id,
            'title' => 'Outro teste',
            'applied_on' => '2026-10-22',
            'status' => 'prepared',
            'counts_toward_classification' => true,
            'purpose' => 'summative',
            'total_points' => $totalPoints,
        ], $items);
    }

    protected function labelAt(InstrumentItem $item, string $label, CarbonInterface $at): void
    {
        $item->label = $label;
        $item->updated_at = $at;
        $item->saveQuietly();
        $item->newQuery()->whereKey($item->getKey())->toBase()->update(['updated_at' => $at]);
    }

    #[Test]
    public function the_grid_suggests_contents_already_used_in_the_class_deduplicated_and_most_recent_first(): void
    {
        $this->inTenant(function (): void {
            $instrument = $this->scenario();
            $other = $this->secondInstrumentInSameClass($instrument, [
                ['code' => 'A1', 'points_possible' => 50],
                ['code' => 'A2', 'points_possible' => 50],
            ]);
            [$q1, $q2] = $instrument->items()->orderBy('id')->get()->all();
            [$a1, $a2] = $other->items()->orderBy('id')->get()->all();

            $this->labelAt($q1, 'Texto narrativo', now()->subDays(3));
            $this->labelAt($q2, 'Inferências', now()->subDays(2));
            $this->labelAt($a1, 'texto NARRATIVO', now()->subDay());
            $this->labelAt($a2, 'A2', now()); // igual ao código: não é conteúdo

            $this->actingAs($this->user)->get("/instruments/{$instrument->ulid}")
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('contentSuggestions', ['texto NARRATIVO', 'Inferências']));
        });
    }

    #[Test]
    public function suggestions_never_include_contents_of_another_class_or_organization(): void
    {
        $foreignUser = User::factory()->create();
        $foreignOrganization = $foreignUser->personalOrganization();

        app(CurrentOrganization::class)->runFor($foreignOrganization, function () use ($foreignUser, $foreignOrganization): void {
            $foreign = $this->scenario($foreignOrganization, $foreignUser);
            $foreign->items()->orderBy('id')->firstOrFail()->update(['label' => 'Conteúdo de outra organização']);
        });

        $this->inTenant(function (): void {
            $instrument = $this->scenario();
            // Outra turma da MESMA organização, de OUTRA disciplina: fora do âmbito (P8.1).
            $this->scenario()->items()->orderBy('id')->firstOrFail()->update(['label' => 'Conteúdo de outra turma']);
            $instrument->items()->orderBy('id')->firstOrFail()->update(['label' => 'Da própria turma']);

            $this->actingAs($this->user)->get("/instruments/{$instrument->ulid}")
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('contentSuggestions', ['Da própria turma']));
        });
    }

    /**
     * Um elemento numa turma nova da disciplina dada, onde `$teacher` tem o papel `$role`.
     */
    protected function instrumentInAnotherClass(Subject $subject, User $teacher, string $role, string $label): Instrument
    {
        $year = AcademicYear::factory()->recycle($this->organization)->create();
        $period = AcademicPeriod::factory()->recycle($this->organization)->for($year)->create();
        $class = SchoolClass::factory()->recycle($this->organization)->create([
            'academic_year_id' => $year->id,
            'subject_id' => $subject->id,
        ]);
        $class->teachers()->attach($teacher, ['role' => $role]);

        $instrument = app(InstrumentBuilder::class)->create($class, [
            'academic_period_id' => $period->id,
            'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
            'title' => 'Teste noutra turma',
            'applied_on' => '2026-10-15',
            'status' => 'prepared',
            'counts_toward_classification' => true,
            'purpose' => 'summative',
            'total_points' => 100,
        ], [['code' => 'C1', 'points_possible' => 100]]);
        $instrument->items()->firstOrFail()->update(['label' => $label]);

        return $instrument;
    }

    #[Test]
    public function suggestions_include_the_teachers_other_classes_of_the_same_subject_but_not_observed_or_colleagues_classes(): void
    {
        $this->inTenant(function (): void {
            $instrument = $this->scenario();
            $subject = $instrument->schoolClass->subject()->firstOrFail();
            $colleague = User::factory()->create();

            $this->instrumentInAnotherClass($subject, $this->user, 'owner', 'Frações equivalentes');
            $this->instrumentInAnotherClass($subject, $this->user, 'observer', 'Só observada');
            $this->instrumentInAnotherClass($subject, $colleague, 'owner', 'Turma de um colega');
            $this->instrumentInAnotherClass(Subject::factory()->recycle($this->organization)->create(), $this->user, 'owner', 'Outra disciplina');

            $this->actingAs($this->user)->get("/instruments/{$instrument->ulid}")
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('contentSuggestions', ['Frações equivalentes']));
        });
    }

    #[Test]
    public function the_create_and_edit_forms_offer_the_same_suggestions_as_the_grid(): void
    {
        $this->inTenant(function (): void {
            $instrument = $this->scenario();
            $subject = $instrument->schoolClass->subject()->firstOrFail();
            $instrument->items()->orderBy('id')->firstOrFail()->update(['label' => 'Da própria turma']);
            $this->instrumentInAnotherClass($subject, $this->user, 'owner', 'Frações equivalentes');

            $this->actingAs($this->user)->get("/classes/{$instrument->schoolClass->ulid}/instruments/create")
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('contentSuggestions', fn ($value): bool => collect($value)->sort()->values()->all() === ['Da própria turma', 'Frações equivalentes']));

            $this->actingAs($this->user)->get("/instruments/{$instrument->ulid}/edit")
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('contentSuggestions', fn ($value): bool => collect($value)->sort()->values()->all() === ['Da própria turma', 'Frações equivalentes']));
        });
    }

    #[Test]
    public function suggestions_are_capped_at_fifty(): void
    {
        $this->inTenant(function (): void {
            $instrument = $this->scenario();
            $items = array_map(fn (int $index) => ['code' => "B{$index}", 'points_possible' => 1], range(1, 60));
            $other = $this->secondInstrumentInSameClass($instrument, $items, 60);

            foreach ($other->items()->orderBy('id')->get() as $index => $item) {
                $item->update(['label' => "Conteúdo {$index}"]);
            }

            $this->actingAs($this->user)->get("/instruments/{$instrument->ulid}")
                ->assertInertia(fn (AssertableInertia $page) => $page->has('contentSuggestions', 50));
        });
    }

    #[Test]
    public function one_put_applies_the_same_content_to_several_questions_and_is_audited_once_with_the_count(): void
    {
        $this->inTenant(function (): void {
            $instrument = $this->scenario();
            [$q1, $q2] = $instrument->items()->orderBy('id')->get()->all();

            $this->actingAs($this->user)
                ->put("/instruments/{$instrument->ulid}/items/labels", ['labels' => [$q1->id => 'Gramática', $q2->id => 'Gramática']])
                ->assertRedirect();

            $this->assertSame('Gramática', $q1->fresh()->label);
            $this->assertSame('Gramática', $q2->fresh()->label);
            $event = AuditEvent::where('event', 'instrument.item_labels_updated')->sole();
            $this->assertSame(2, $event->properties['changed'] ?? null);
        });
    }
}
