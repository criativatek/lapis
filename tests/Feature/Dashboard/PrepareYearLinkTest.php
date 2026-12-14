<?php

namespace Tests\Feature\Dashboard;

use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;

/**
 * A ligação «Preparar este ano letivo» na lista de preparação do Painel (9.4, 9.10):
 * só para um ano em curso posterior a outro que ainda não tem turmas do professor
 * nem perfis, e desaparece sozinha quando há uma coisa ou outra.
 */
class PrepareYearLinkTest extends TestCase
{
    use RefreshDatabase, SubscribesOrganizations;

    private User $teacher;

    private AcademicYear $previous;

    private AcademicYear $current;

    protected function setUp(): void
    {
        parent::setUp();

        // O relógio ANTES de qualquer dado.
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));

        $this->teacher = User::factory()->create();
        $organization = $this->teacher->personalOrganization();
        $this->subscribeOrganizationTo($organization, 'pro');

        $this->previous = $this->forTenant($organization, fn () => AcademicYear::factory()->recycle($organization)->closed()
            ->create(['label' => '2025/2026', 'starts_on' => '2025-09-01', 'ends_on' => '2026-08-31']));
        $this->current = $this->forTenant($organization, fn () => AcademicYear::factory()->recycle($organization)->active()
            ->create(['label' => '2026/2027', 'starts_on' => '2026-09-01', 'ends_on' => '2027-08-31']));
    }

    private function dashboard(): TestResponse
    {
        return $this->actingAs($this->teacher)->get(route('dashboard'))->assertOk();
    }

    #[Test]
    public function a_new_year_with_nothing_prepared_offers_the_link(): void
    {
        $this->dashboard()->assertInertia(fn (Assert $page) => $page
            ->where('readiness.prepare_year.label', 'Preparar este ano letivo')
            ->where('readiness.prepare_year.href', route('academic-years.prepare', $this->current)));
    }

    #[Test]
    public function the_only_year_has_nothing_to_prepare_from(): void
    {
        $this->forTenant($this->teacher->personalOrganization(), fn () => $this->previous->delete());

        $this->dashboard()->assertInertia(fn (Assert $page) => $page->missing('readiness.prepare_year'));
    }

    #[Test]
    public function a_class_of_the_teacher_in_the_year_makes_the_link_disappear(): void
    {
        $organization = $this->teacher->personalOrganization();
        $this->forTenant($organization, function () use ($organization): void {
            $subject = Subject::factory()->recycle($organization)->create();
            $class = SchoolClass::factory()->recycle($organization)->create(['academic_year_id' => $this->current->id, 'subject_id' => $subject->id]);
            $class->teachers()->attach($this->teacher, ['role' => 'owner']);
        });

        $this->dashboard()->assertInertia(fn (Assert $page) => $page->missing('readiness.prepare_year'));
    }

    #[Test]
    public function a_profile_in_the_year_makes_the_link_disappear(): void
    {
        $organization = $this->teacher->personalOrganization();
        $this->forTenant($organization, fn () => AssessmentProfile::factory()->recycle($organization)->create(['academic_year_id' => $this->current->id]));

        $this->dashboard()->assertInertia(fn (Assert $page) => $page->missing('readiness.prepare_year'));
    }

    #[Test]
    public function a_closed_year_being_consulted_does_not_offer_the_link(): void
    {
        $this->actingAs($this->teacher)
            ->withSession(['academic_year_id' => $this->previous->id])
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page->missing('readiness.prepare_year'));
    }

    /**
     * @template TValue
     *
     * @param  callable(): TValue  $callback
     * @return TValue
     */
    private function forTenant(Organization $organization, callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($organization, $callback);
    }
}
