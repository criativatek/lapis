<?php

namespace Tests\Feature\Classes;

use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\AssessmentProfileVersion;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * «Nova turma» — what the form is given to choose from, and who may create what
 * is missing. A class needs an academic year and a subject; any member can
 * create a class, but only the organization's owner can create those two.
 */
class ClassCreateFormTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_new_owner_gets_empty_lists_and_may_create_both_prerequisites(): void
    {
        $owner = User::factory()->create();

        $this->actingAs($owner)->get('/classes/create')->assertOk()->assertInertia(
            fn (Assert $page) => $page
                ->component('classes/Create')
                ->where('academicYears', [])
                ->where('subjects', [])
                ->where('canCreateAcademicYear', true)
                ->where('canCreateSubject', true),
        );
    }

    #[Test]
    public function a_member_who_is_not_the_owner_may_not_create_the_prerequisites(): void
    {
        $owner = User::factory()->create();
        $organization = $owner->personalOrganization();
        $colleague = User::factory()->create();
        $organization->members()->attach($colleague, ['joined_at' => now()]);

        $this->withSession(['organization_id' => $organization->id])
            ->actingAs($colleague)
            ->get('/classes/create')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('canCreateAcademicYear', false)
                ->where('canCreateSubject', false));
    }

    #[Test]
    public function the_lists_are_filled_once_the_year_and_the_subject_exist(): void
    {
        $owner = User::factory()->create();
        $organization = $owner->personalOrganization();

        app(CurrentOrganization::class)->runFor($organization, function () use ($organization): void {
            AcademicYear::factory()->recycle($organization)->create(['label' => '2026/2027']);
            Subject::factory()->recycle($organization)->create(['name' => 'Matemática']);
        });

        $this->actingAs($owner)->get('/classes/create')->assertInertia(
            fn (Assert $page) => $page
                ->has('academicYears', 1)
                ->where('academicYears.0.label', '2026/2027')
                ->has('subjects', 1)
                ->where('subjects.0.label', 'Matemática'),
        );
    }

    #[Test]
    public function the_profile_options_carry_their_academic_year_so_the_form_can_rank_and_name_them(): void
    {
        $owner = User::factory()->create();
        $organization = $owner->personalOrganization();

        app(CurrentOrganization::class)->runFor($organization, function () use ($organization): void {
            $old = AcademicYear::factory()->recycle($organization)->create(['label' => '2025/2026']);
            $subject = Subject::factory()->recycle($organization)->create();
            $this->activeProfile($organization, $old, $subject, 'Perfil antigo');
        });

        $this->actingAs($owner)->get('/classes/create')->assertInertia(
            fn (Assert $page) => $page
                ->has('profiles', 1)
                ->where('profiles.0.label', 'Perfil antigo')
                ->where('profiles.0.academic_year', '2025/2026'),
        );
    }

    #[Test]
    public function the_class_page_lists_the_profiles_of_its_own_year_first_and_names_the_other_years(): void
    {
        $owner = User::factory()->create();
        $organization = $owner->personalOrganization();

        $class = app(CurrentOrganization::class)->runFor($organization, function () use ($organization, $owner): SchoolClass {
            $old = AcademicYear::factory()->recycle($organization)->create(['label' => '2025/2026']);
            $current = AcademicYear::factory()->recycle($organization)->create(['label' => '2026/2027']);
            $subject = Subject::factory()->recycle($organization)->create();
            $this->activeProfile($organization, $old, $subject, 'Antigo');
            $this->activeProfile($organization, $current, $subject, 'Atual');

            $class = SchoolClass::factory()->recycle($organization)->create([
                'academic_year_id' => $current->id,
                'subject_id' => $subject->id,
                'assessment_profile_version_id' => null,
            ]);
            $class->teachers()->attach($owner, ['role' => 'owner']);

            return $class;
        });

        $this->actingAs($owner)->get("/classes/{$class->ulid}")->assertInertia(
            fn (Assert $page) => $page
                ->has('availableProfiles', 2)
                ->where('availableProfiles.0.label', fn (string $label) => str_starts_with($label, 'Atual · ') && ! str_contains($label, '2025/2026'))
                ->where('availableProfiles.1.label', fn (string $label) => str_starts_with($label, 'Antigo · ') && str_ends_with($label, ' · 2025/2026')),
        );
    }

    private function activeProfile(Organization $organization, AcademicYear $year, Subject $subject, string $name): void
    {
        $profile = AssessmentProfile::factory()->recycle($organization)->create([
            'academic_year_id' => $year->id,
            'subject_id' => $subject->id,
            'name' => $name,
        ]);
        $version = AssessmentProfileVersion::factory()->recycle($organization)->create([
            'assessment_profile_id' => $profile->id,
            'status' => 'active',
        ]);
        $profile->forceFill(['current_version_id' => $version->id])->save();
    }
}
