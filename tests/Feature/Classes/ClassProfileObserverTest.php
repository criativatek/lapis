<?php

namespace Tests\Feature\Classes;

use App\Models\ClassProfileMigration;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\MigratesPercentageClassToLevels;
use Tests\TestCase;

/**
 * Um observador da turma consulta, mas não aplica uma versão do perfil à turma:
 * mudar o perfil altera a regra pela qual a turma é avaliada (E10). O titular e
 * os coprofessores mantêm a porta.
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
    public function the_owner_and_a_co_teacher_keep_the_door(): void
    {
        ['class' => $class] = $this->percentageClassWithProposals();
        $coTeacher = $this->member($class, 'co_teacher');

        $this->as($coTeacher)->get("/classes/{$class->ulid}/profile-migration?to={$this->levelVersion->ulid}")->assertOk();
        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/profile-migration?to={$this->levelVersion->ulid}")->assertOk();
        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}")
            ->assertInertia(fn (Assert $page) => $page->where('schoolClass.profile_update.version_number', $this->levelVersion->version_number));
    }
}
