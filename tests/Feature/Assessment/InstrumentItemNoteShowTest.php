<?php

namespace Tests\Feature\Assessment;

use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\Instrument;
use App\Models\InstrumentType;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Services\Assessment\InstrumentBuilder;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * F1-F: a grelha já não leva o texto do comentário da questão (instrument_items.criterion_note), só
 * `has_criterion_note` e a ulid da questão; o texto lê-se ao abrir, em
 * `GET instruments/{instrument}/items/{item}/note`, com a autorização da própria grelha (`view`).
 */
class InstrumentItemNoteShowTest extends TestCase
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

    protected function inTenant(callable $callback, ?Organization $organization = null): mixed
    {
        return app(CurrentOrganization::class)->runFor($organization ?? $this->organization, $callback);
    }

    protected function makeInstrument(?User $teacher = null, string $role = 'owner', ?Organization $organization = null): Instrument
    {
        $organization ??= $this->organization;
        $year = AcademicYear::factory()->recycle($organization)->create();
        $period = AcademicPeriod::factory()->recycle($organization)->for($year)->create();
        $subject = Subject::factory()->recycle($organization)->create();
        $class = SchoolClass::factory()->recycle($organization)->create([
            'academic_year_id' => $year->id,
            'subject_id' => $subject->id,
        ]);

        if ($teacher !== null) {
            $class->teachers()->attach($teacher, ['role' => $role]);
        }

        return app(InstrumentBuilder::class)->create($class, [
            'academic_period_id' => $period->id,
            'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
            'title' => 'Apresentação oral',
            'applied_on' => '2026-10-15',
            'status' => 'prepared',
            'counts_toward_classification' => true,
            'purpose' => 'summative',
            'total_points' => 100,
        ], [
            ['code' => 'Q1', 'points_possible' => 50],
            ['code' => 'Q2', 'points_possible' => 50, 'criterion_note' => 'Audibilidade 5 + dicção 10'],
        ]);
    }

    protected function noteUrl(Instrument $instrument, string $itemUlid): string
    {
        return "/instruments/{$instrument->ulid}/items/{$itemUlid}/note";
    }

    #[Test]
    public function the_grid_says_which_questions_have_a_comment_but_never_carries_the_text(): void
    {
        $this->inTenant(function (): void {
            $instrument = $this->makeInstrument($this->user);
            [$q1, $q2] = $instrument->items()->get()->all();

            $response = $this->actingAs($this->user)->get("/instruments/{$instrument->ulid}");

            $response->assertInertia(fn (AssertableInertia $page) => $page
                ->where('items.0.ulid', $q1->ulid)
                ->where('items.0.has_criterion_note', false)
                ->where('items.1.ulid', $q2->ulid)
                ->where('items.1.has_criterion_note', true)
                ->missing('items.0.criterion_note')
                ->missing('items.1.criterion_note'));
            $this->assertStringNotContainsString('dicção', (string) $response->getContent());
        });
    }

    #[Test]
    public function the_comment_is_read_on_opening_and_never_cached(): void
    {
        $this->inTenant(function (): void {
            $instrument = $this->makeInstrument($this->user);
            $q2 = $instrument->items()->get()->last();

            $response = $this->actingAs($this->user)->getJson($this->noteUrl($instrument, $q2->ulid));

            $response->assertOk()->assertExactJson(['note' => 'Audibilidade 5 + dicção 10']);
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        });
    }

    #[Test]
    public function a_question_without_a_comment_answers_null(): void
    {
        $this->inTenant(function (): void {
            $instrument = $this->makeInstrument($this->user);
            $q1 = $instrument->items()->get()->first();

            $this->actingAs($this->user)->getJson($this->noteUrl($instrument, $q1->ulid))
                ->assertOk()
                ->assertExactJson(['note' => null]);
        });
    }

    #[Test]
    public function an_observer_of_the_class_reads_it_as_they_already_see_the_grid(): void
    {
        $this->inTenant(function (): void {
            $instrument = $this->makeInstrument($this->user, 'observer');
            $q2 = $instrument->items()->get()->last();

            $this->actingAs($this->user)->getJson($this->noteUrl($instrument, $q2->ulid))
                ->assertOk()
                ->assertExactJson(['note' => 'Audibilidade 5 + dicção 10']);
        });
    }

    #[Test]
    public function a_question_of_another_instrument_is_not_found(): void
    {
        $this->inTenant(function (): void {
            $instrument = $this->makeInstrument($this->user);
            $other = $this->makeInstrument($this->user);
            $foreignQuestion = $other->items()->get()->last();

            $this->actingAs($this->user)->getJson($this->noteUrl($instrument, $foreignQuestion->ulid))->assertNotFound();
        });
    }

    #[Test]
    public function an_unknown_question_is_not_found(): void
    {
        $this->inTenant(function (): void {
            $instrument = $this->makeInstrument($this->user);

            $this->actingAs($this->user)->getJson($this->noteUrl($instrument, '01ARZ3NDEKTSV4RRFFQ69G5FAV'))->assertNotFound();
        });
    }

    #[Test]
    public function a_teacher_who_does_not_teach_the_class_is_refused(): void
    {
        $this->inTenant(function (): void {
            $instrument = $this->makeInstrument();
            $q2 = $instrument->items()->get()->last();

            $this->actingAs($this->user)->getJson($this->noteUrl($instrument, $q2->ulid))->assertForbidden();
        });
    }

    #[Test]
    public function an_instrument_of_another_organization_is_not_found(): void
    {
        $stranger = User::factory()->create();
        $foreignOrganization = $stranger->personalOrganization();
        [$instrument, $q2Ulid] = $this->inTenant(function () use ($stranger, $foreignOrganization): array {
            $instrument = $this->makeInstrument($stranger, 'owner', $foreignOrganization);

            return [$instrument, $instrument->items()->get()->last()->ulid];
        }, $foreignOrganization);

        $this->inTenant(function () use ($instrument, $q2Ulid): void {
            $response = $this->actingAs($this->user)->getJson($this->noteUrl($instrument, $q2Ulid));

            $response->assertNotFound();
            $this->assertStringNotContainsString('dicção', (string) $response->getContent());
        });
    }

    /** GM-07 (DR-5): o mesmo na «Análise do instrumento» — só se existe, sem o texto. */
    #[Test]
    public function the_instrument_analysis_says_which_questions_have_criteria_without_the_text(): void
    {
        $this->inTenant(function (): void {
            $instrument = $this->makeInstrument($this->user);
            $items = $instrument->items()->get();

            $this->actingAs($this->user)
                ->get("/instruments/{$instrument->ulid}/resultados")
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->component('instruments/Results', false)
                    ->where('can_edit', true)
                    ->where('item_analysis.questions.0.item_ulid', $items[0]->ulid)
                    ->where('item_analysis.questions.0.has_criterion_note', false)
                    ->where('item_analysis.questions.1.item_id', $items[1]->id)
                    ->where('item_analysis.questions.1.has_criterion_note', true)
                    ->missing('item_analysis.questions.1.criterion_note'))
                // Marcador sem acentos: no JSON da página o «ç» de «dicção» sai escapado,
                // e procurar o texto inteiro passaria mesmo que ele lá estivesse.
                ->assertDontSee('Audibilidade 5', false);
        });
    }

    #[Test]
    public function an_observer_reads_the_criteria_from_the_analysis_but_cannot_change_them(): void
    {
        $this->inTenant(function (): void {
            $instrument = $this->makeInstrument($this->user, 'observer');
            $second = $instrument->items()->get()[1];

            $this->actingAs($this->user)
                ->get("/instruments/{$instrument->ulid}/resultados")
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->component('instruments/Results', false)
                    ->where('can_edit', false)
                    ->where('item_analysis.questions.1.has_criterion_note', true));

            $this->actingAs($this->user)->getJson($this->noteUrl($instrument, $second->ulid))
                ->assertOk()
                ->assertJson(['note' => $second->criterion_note]);

            $this->actingAs($this->user)
                ->put("/instruments/{$instrument->ulid}/items/notes", ['notes' => [$second->id => 'Outro critério']])
                ->assertForbidden();
            $this->assertSame($second->criterion_note, $second->fresh()->criterion_note);
        });
    }
}
