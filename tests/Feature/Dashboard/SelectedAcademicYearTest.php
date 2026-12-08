<?php

namespace Tests\Feature\Dashboard;

use App\Models\AcademicYear;
use App\Models\AcademicYearStatus;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Dashboard\Concerns\BuildsDashboardFixtures;
use Tests\TestCase;

/**
 * Decisões 9.7 e 9.8: o Painel segue o ano letivo escolhido na barra superior
 * (e só avisa quando não é o em curso), e a prontidão do ano é guia, não porta.
 * O relógio fica PARADO (BuildsDashboardFixtures) antes de se criar dados.
 */
class SelectedAcademicYearTest extends TestCase
{
    use BuildsDashboardFixtures, RefreshDatabase;

    private AcademicYear $currentYear;

    private AcademicYear $previousYear;

    private SchoolClass $previousClass;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootDashboardFixtures();

        $this->currentYear = $this->inTenant($this->organization, function (): AcademicYear {
            $year = $this->schoolClass->academicYear;
            $year->forceFill(['status' => AcademicYearStatus::Active])->save();

            return $year;
        });

        $this->previousYear = $this->inTenant($this->organization, fn (): AcademicYear => AcademicYear::factory()
            ->recycle($this->organization)
            ->closed()
            ->create(['starts_on' => '2025-09-01', 'ends_on' => '2026-08-31']));

        $this->previousClass = $this->inTenant($this->organization, function (): SchoolClass {
            $class = SchoolClass::factory()->recycle($this->organization)->create([
                'academic_year_id' => $this->previousYear->id,
                'subject_id' => $this->schoolClass->subject_id,
                'label' => '6.º B',
            ]);
            $class->teachers()->attach($this->teacher, ['role' => 'owner']);

            return $class;
        });
    }

    #[Test]
    public function without_a_selection_the_painel_shows_the_current_year_and_no_notice(): void
    {
        $this->slotFor($this->schoolClass, 1, '08:30', '10:00');

        $this->asTeacher()->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('dashboard.context.academic_year.ulid', $this->currentYear->ulid)
            ->where('dashboard.context.viewing_other_year', false)
            ->where('dashboard.context.current_academic_year', null)
            ->where('dashboard.context.applies_to_today', true)
            ->where('dashboard.classes.0.label', '7.º A')
            ->where('dashboard.day.available', true));
    }

    #[Test]
    public function the_painel_follows_the_year_chosen_in_the_session_in_every_year_scoped_block(): void
    {
        $this->slotFor($this->schoolClass, 1, '08:30', '10:00');
        $this->lessonFor($this->schoolClass, '2026-10-23 10:00:00');
        $this->lessonFor($this->previousClass, '2026-05-04 10:00:00');

        $this->asTeacher()->withSession(['academic_year_id' => $this->previousYear->id])
            ->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
                // Cabeçalho e contexto.
            ->where('dashboard.context.academic_year.ulid', $this->previousYear->ulid)
            ->where('dashboard.context.viewing_other_year', true)
            ->where('dashboard.context.current_academic_year.ulid', $this->currentYear->ulid)
            ->where('dashboard.context.applies_to_today', false)
                // Turmas e pendências: só as do ano escolhido.
            ->where('dashboard.context.class_count', 1)
            ->has('dashboard.classes', 1)
            ->where('dashboard.classes.0.label', '6.º B')
            ->where('dashboard.pending.counts.summaries_missing', 1)
                // Hoje não pertence ao ano escolhido: sem régua do dia, sem horário projetado, sem período.
            ->where('dashboard.day.available', false)
            ->where('dashboard.week.has_timetable', false)
            ->where('dashboard.period', null)
                // Prontidão: as turmas são as do ano escolhido.
            ->where('readiness.can_work', true)
            ->where('readiness.items.2.id', 'class')
            ->where('readiness.items.2.completed', true));
    }

    #[Test]
    public function the_records_links_carry_the_selected_year(): void
    {
        $this->asTeacher()->withSession(['academic_year_id' => $this->previousYear->id])
            ->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('dashboard.classes.0.hrefs.records', route('records.index', ['year' => $this->previousYear->ulid])));
    }

    #[Test]
    public function a_session_year_of_another_organization_is_ignored(): void
    {
        $stranger = User::factory()->create();
        $foreignYear = $this->inTenant($stranger->personalOrganization(), fn (): AcademicYear => AcademicYear::factory()
            ->recycle($stranger->personalOrganization())
            ->active()
            ->create());

        $this->asTeacher()->withSession(['academic_year_id' => $foreignYear->id])
            ->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('dashboard.context.academic_year.ulid', $this->currentYear->ulid)
            ->where('dashboard.context.viewing_other_year', false)
            ->where('dashboard.classes.0.label', '7.º A'));
    }

    #[Test]
    public function selecting_the_current_year_explicitly_shows_no_notice(): void
    {
        $this->asTeacher()->withSession(['academic_year_id' => $this->currentYear->id])
            ->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('dashboard.context.viewing_other_year', false)
            ->where('dashboard.context.current_academic_year', null));
    }

    #[Test]
    public function another_year_that_contains_today_still_gets_the_day(): void
    {
        $this->inTenant($this->organization, fn () => $this->previousYear->forceFill(['ends_on' => '2026-12-31'])->save());
        $this->slotFor($this->previousClass, 1, '09:00', '10:00');

        $this->asTeacher()->withSession(['academic_year_id' => $this->previousYear->id])
            ->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('dashboard.context.viewing_other_year', true)
            ->where('dashboard.context.applies_to_today', true)
            ->where('dashboard.day.available', true));
    }

    #[Test]
    public function the_readiness_never_gates_the_blocks_a_year_and_a_class_without_a_profile_are_enough(): void
    {
        $this->slotFor($this->schoolClass, 1, '08:30', '10:00');

        $this->asTeacher()->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('readiness.is_ready', false)
            ->where('readiness.can_work', true)
            ->where('readiness.items.0.tier', 'essential')
            ->where('readiness.items.0.completed', true)
            ->where('readiness.items.2.id', 'class')
            ->where('readiness.items.2.completed', true)
            ->where('readiness.items.3.id', 'assessment_profile')
            ->where('readiness.items.3.tier', 'assess')
            ->where('readiness.items.3.completed', false)
            ->where('readiness.items.4.tier', 'assess')
            ->where('dashboard.day.available', true)
            ->where('dashboard.classes.0.label', '7.º A')
            ->where('dashboard.classes.0.has_profile', false));
    }

    #[Test]
    public function without_any_academic_year_nothing_can_work_yet(): void
    {
        $teacher = User::factory()->create();

        $this->actingAs($teacher)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('readiness.can_work', false)
            ->where('readiness.items.0.tier', 'essential')
            ->where('readiness.items.0.is_next', true));
    }

    #[Test]
    public function a_member_who_can_do_nothing_is_not_handed_impossible_next_steps(): void
    {
        $owner = User::factory()->create();
        $organization = $owner->personalOrganization();
        $this->inTenant($organization, fn () => AcademicYear::factory()->recycle($organization)->active()->create());
        $member = User::factory()->create();
        $organization->members()->attach($member, ['joined_at' => now()]);

        $this->withSession(['organization_id' => $organization->id])->actingAs($member)
            ->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('readiness.can_work', true)
            ->where('readiness.items.1.id', 'subjects')
            ->where('readiness.items.1.can_act', false)
            ->where('readiness.items.1.cta', null)
                // A turma precisa de disciplinas: sem elas não é passo de ninguém.
            ->where('readiness.items.2.can_act', false)
            ->where('readiness.items.3.can_act', false)
            ->where('readiness.items.3.is_next', false)
            ->where('readiness.items.3.cta', null)
            ->where('readiness.items.4.can_act', false)
            ->where('dashboard.context.class_count', 0));
    }

    #[Test]
    public function another_organizations_years_never_reach_the_readiness(): void
    {
        $stranger = User::factory()->create();
        $this->inTenant($stranger->personalOrganization(), fn () => AcademicYear::factory()->recycle($stranger->personalOrganization())->active()->create());

        $teacher = User::factory()->create();

        $this->actingAs($teacher)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('readiness.can_work', false)
            ->where('dashboard.context.academic_year', null));
    }
}
