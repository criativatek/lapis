<?php

namespace Tests\Feature\Classes;

use App\Models\ClassProfileMigration;
use App\Models\OrganizationType;
use App\Models\Scale;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Assessment\ProfileBuilder;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\MigratesPercentageClassToLevels;
use Tests\TestCase;

/**
 * Só o professor titular aplica uma versão do perfil à turma (9.5): mudar o perfil
 * altera a regra pela qual a turma é avaliada. Os coprofessores e os observadores
 * consultam, e a página diz porquê. Numa organização pessoal, uma turma sem
 * titular cai de volta no dono da organização que a leciona.
 */
class ClassProfileObserverTest extends TestCase
{
    use MigratesPercentageClassToLevels, RefreshDatabase;

    protected User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seedTeacherAndDemo();
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession(['organization_id' => $this->teacher->personalOrganization()->id]);
    }

    private function member(SchoolClass $class, string $role): User
    {
        $user = User::factory()->create();
        $this->teacher->personalOrganization()->members()->attach($user, ['joined_at' => now()]);
        $this->inTenant(fn () => $class->teachers()->attach($user, ['role' => $role]));

        return $user;
    }

    #[Test]
    public function an_observer_can_neither_preview_nor_confirm_nor_swap_the_profile_and_is_not_offered_the_review(): void
    {
        ['class' => $class] = $this->percentageClassWithProposals();
        $observer = $this->member($class, 'observer');

        $this->as($observer)->get("/classes/{$class->ulid}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('schoolClass.profile_update', null));

        $this->as($observer)->get("/classes/{$class->ulid}/profile-migration?to={$this->levelVersion->ulid}")->assertForbidden();
        $this->as($observer)
            ->post("/classes/{$class->ulid}/profile-migration", ['to_version' => $this->levelVersion->ulid, 'reason' => 'Sem autorização.'])
            ->assertForbidden();
        $this->as($observer)
            ->put("/classes/{$class->ulid}/profile", ['assessment_profile_version_id' => $this->levelVersion->id])
            ->assertForbidden();

        $this->assertSame(0, ClassProfileMigration::withoutGlobalScopes()->count());
        $this->assertSame($this->percentageVersion->id, SchoolClass::withoutGlobalScopes()->find($class->id)->assessment_profile_version_id);
    }

    #[Test]
    public function the_titular_keeps_the_door(): void
    {
        ['class' => $class] = $this->percentageClassWithProposals();

        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/profile-migration?to={$this->levelVersion->ulid}")->assertOk();
        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('schoolClass.can_apply_profile', true)
                ->where('schoolClass.profile_update.version_number', $this->levelVersion->version_number)
                ->where('schoolClass.profile_update_blocked', null));
    }

    #[Test]
    public function a_co_teacher_can_neither_preview_nor_confirm_nor_swap_and_is_told_why(): void
    {
        ['class' => $class] = $this->percentageClassWithProposals();
        $coTeacher = $this->member($class, 'co_teacher');

        $this->as($coTeacher)->get("/classes/{$class->ulid}/profile-migration?to={$this->levelVersion->ulid}")->assertForbidden();
        $this->as($coTeacher)
            ->post("/classes/{$class->ulid}/profile-migration", ['to_version' => $this->levelVersion->ulid, 'reason' => 'Sem autorização.'])
            ->assertForbidden();
        $this->as($coTeacher)
            ->put("/classes/{$class->ulid}/profile", ['assessment_profile_version_id' => $this->levelVersion->id])
            ->assertForbidden();

        // A página não oferece nada, mas diz que há uma versão por rever e quem a aplica.
        $this->as($coTeacher)->get("/classes/{$class->ulid}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('schoolClass.can_apply_profile', false)
                ->where('schoolClass.profile_update', null)
                ->where('schoolClass.profile_update_blocked.version_number', $this->levelVersion->version_number));

        $this->assertSame(0, ClassProfileMigration::withoutGlobalScopes()->count());
        $this->assertSame($this->percentageVersion->id, SchoolClass::withoutGlobalScopes()->find($class->id)->assessment_profile_version_id);
    }

    #[Test]
    public function the_organization_owner_who_does_not_hold_the_class_is_not_the_titular_in_an_institution(): void
    {
        ['class' => $class] = $this->percentageClassWithProposals();
        $organization = $this->teacher->personalOrganization();

        // A organização passa a institucional: o responsável é o dono, mas a turma é de um colega titular.
        $colleague = $this->member($class, 'owner');
        $this->inTenant(fn () => $class->teachers()->detach($this->teacher));
        $organization->forceFill(['type' => OrganizationType::Institutional])->save();

        app(CurrentOrganization::class)->runFor($organization, function () use ($class, $colleague): void {
            $loaded = SchoolClass::findOrFail($class->id);
            $this->assertTrue(Gate::forUser($colleague)->allows('applyProfileVersion', $loaded));
            $this->assertFalse(Gate::forUser($this->teacher)->allows('applyProfileVersion', $loaded));
        });
    }

    #[Test]
    public function the_organization_owner_who_teaches_as_a_co_teacher_is_not_the_titular_in_an_institution(): void
    {
        ['class' => $class] = $this->percentageClassWithProposals();
        $organization = $this->teacher->personalOrganization();

        $colleague = $this->member($class, 'owner');
        $this->inTenant(fn () => $class->teachers()->updateExistingPivot($this->teacher->id, ['role' => 'co_teacher']));
        $organization->forceFill(['type' => OrganizationType::Institutional])->save();

        app(CurrentOrganization::class)->runFor($organization, function () use ($class, $colleague): void {
            $loaded = SchoolClass::findOrFail($class->id);
            $this->assertFalse(Gate::forUser($this->teacher)->allows('applyProfileVersion', $loaded));
            $this->assertTrue(Gate::forUser($colleague)->allows('applyProfileVersion', $loaded));
        });
    }

    #[Test]
    public function a_personal_class_without_a_titular_falls_back_to_the_organization_owner_who_teaches_it(): void
    {
        ['class' => $class] = $this->percentageClassWithProposals();
        $this->inTenant(fn () => $class->teachers()->updateExistingPivot($this->teacher->id, ['role' => 'co_teacher']));
        $coTeacher = $this->member($class, 'co_teacher');
        $observerOwner = $this->member($class, 'observer');

        $this->inTenant(function () use ($class, $coTeacher, $observerOwner): void {
            $loaded = SchoolClass::findOrFail($class->id);

            // Sem titular, numa organização pessoal: o dono que leciona (não observador) aplica.
            $this->assertTrue(Gate::forUser($this->teacher)->allows('applyProfileVersion', $loaded));
            // Um coprofessor que não é o dono, e um observador, não.
            $this->assertFalse(Gate::forUser($coTeacher)->allows('applyProfileVersion', $loaded));
            $this->assertFalse(Gate::forUser($observerOwner)->allows('applyProfileVersion', $loaded));
        });
    }

    #[Test]
    public function a_co_teacher_is_not_offered_the_profile_change_and_cannot_switch_to_another_subjects_profile(): void
    {
        ['class' => $class] = $this->percentageClassWithProposals();
        $coTeacher = $this->member($class, 'co_teacher');
        $target = $this->inTenant(fn () => Subject::factory()->recycle($this->teacher->personalOrganization())->create(['name' => 'Francês']));
        $versionId = $this->inTenant(function () use ($class, $target): int {
            $profile = app(ProfileBuilder::class)->create(
                ['name' => 'Oral', 'academic_year_id' => $class->academic_year_id, 'subject_id' => $target->id],
                Scale::where('name', 'Escala 1 a 5')->firstOrFail()->id,
                $class->profileVersion->domains()->with('domain')->get()
                    ->map(fn ($profileDomain): array => ['name' => (string) $profileDomain->domain->name, 'weight' => (float) $profileDomain->weight_percent])->values()->all(),
                ['7.º'],
            );

            return (int) app(ActivateProfileVersion::class)->activate($profile->refresh()->draftVersion(), $this->teacher)->id;
        });

        $this->as($coTeacher)->get("/classes/{$class->ulid}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('schoolClass.can_apply_profile', false));
        $this->as($coTeacher)->put("/classes/{$class->ulid}/profile", ['assessment_profile_version_id' => $versionId])->assertForbidden();

        $this->assertSame($this->percentageVersion->id, SchoolClass::withoutGlobalScopes()->find($class->id)->assessment_profile_version_id);
    }
}
