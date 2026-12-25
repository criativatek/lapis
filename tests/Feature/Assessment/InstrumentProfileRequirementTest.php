<?php

namespace Tests\Feature\Assessment;

use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\AssessmentProfileVersion;
use App\Models\Module;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * F1 — «a turma não tem perfil de avaliação» resolvido no próprio formulário
 * do elemento: o servidor diz o que falta, que perfis servem, quem pode
 * associar e para onde se volta; a associação é a de sempre, com a policy de
 * sempre.
 */
class InstrumentProfileRequirementTest extends TestCase
{
    use RefreshDatabase;

    protected User $teacher;

    protected Organization $organization;

    protected AcademicYear $year;

    protected Subject $subject;

    protected SchoolClass $class;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->teacher = User::factory()->create(['name' => 'Ana Titular']);
        $this->organization = $this->teacher->personalOrganization();

        $this->inTenant(function (): void {
            $this->year = AcademicYear::factory()->recycle($this->organization)->create();
            $this->subject = Subject::factory()->recycle($this->organization)->create();
            $this->class = SchoolClass::factory()->recycle($this->organization)->create([
                'label' => '7.º B',
                'academic_year_id' => $this->year->id,
                'subject_id' => $this->subject->id,
                'assessment_profile_version_id' => null,
            ]);
            $this->class->teachers()->attach($this->teacher, ['role' => 'owner']);
        });
    }

    protected function inTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->organization, $callback);
    }

    private function activeProfile(string $name, ?Organization $organization = null, ?int $yearId = null, ?int $subjectId = null): AssessmentProfileVersion
    {
        $organization ??= $this->organization;

        return app(CurrentOrganization::class)->runFor($organization, function () use ($organization, $name, $yearId, $subjectId): AssessmentProfileVersion {
            $profile = AssessmentProfile::factory()->recycle($organization)->create([
                'academic_year_id' => $yearId ?? $this->year->id,
                'subject_id' => $subjectId ?? $this->subject->id,
                'name' => $name,
            ]);
            $version = AssessmentProfileVersion::factory()->recycle($organization)->create([
                'assessment_profile_id' => $profile->id,
                'status' => 'active',
            ]);
            $profile->forceFill(['current_version_id' => $version->id])->save();

            return $version;
        });
    }

    /**
     * Um perfil em preparação a sério: sem versão disponível e com uma versão
     * em rascunho (ou, com $status, uma versão noutro estado — arquivada).
     */
    private function draftProfile(string $name, ?Organization $organization = null, ?int $subjectId = null, string $status = 'draft'): AssessmentProfile
    {
        $organization ??= $this->organization;

        return app(CurrentOrganization::class)->runFor($organization, function () use ($organization, $name, $subjectId, $status): AssessmentProfile {
            $profile = AssessmentProfile::factory()->recycle($organization)->create([
                'academic_year_id' => $this->year->id,
                'subject_id' => $subjectId ?? $this->subject->id,
                'name' => $name,
            ]);
            AssessmentProfileVersion::factory()->recycle($organization)->create([
                'assessment_profile_id' => $profile->id,
                'status' => $status,
            ]);

            return $profile;
        });
    }

    private function describe(User $user, ?Organization $organization = null): TestResponse
    {
        return $this->actingAs($user)
            ->withSession(['organization_id' => ($organization ?? $this->organization)->id])
            ->getJson("/classes/{$this->class->ulid}/profile-requirement");
    }

    private function createPage(?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->teacher)
            ->withSession(['organization_id' => $this->organization->id])
            ->get("/classes/{$this->class->ulid}/instruments/create");
    }

    private function coTeacher(): User
    {
        $member = User::factory()->create(['name' => 'Rui Coprofessor']);
        $this->organization->members()->attach($member, ['joined_at' => now()]);
        $this->inTenant(fn () => $this->class->teachers()->attach($member, ['role' => 'co_teacher']));

        return $member;
    }

    #[Test]
    public function the_create_page_offers_the_one_compatible_profile_and_the_way_back(): void
    {
        $version = $this->activeProfile('Matemática 7.º');

        $this->createPage()->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('instruments/Create')
            ->where('profileRequirement.state', 'compatible')
            ->where('profileRequirement.has_profile', false)
            ->where('profileRequirement.can_associate', true)
            ->where('profileRequirement.sole_profile.version_id', $version->id)
            ->where('profileRequirement.sole_profile.name', 'Matemática 7.º')
            ->has('profileRequirement.profiles', 1)
            ->where('profileRequirement.associate_url', "/classes/{$this->class->ulid}/profile")
            ->where('profileRequirement.return_url', "/classes/{$this->class->ulid}/instruments/create")
            ->where('profileRequirement.class.label', '7.º B')
            ->where('profileRequirement.who_can_associate', null));
    }

    #[Test]
    public function a_class_that_already_has_a_profile_gets_no_resolution(): void
    {
        $version = $this->activeProfile('Matemática 7.º');
        $this->inTenant(fn () => $this->class->update(['assessment_profile_version_id' => $version->id]));

        $this->createPage()->assertOk()->assertInertia(fn (Assert $page) => $page->where('profileRequirement', null));
    }

    #[Test]
    public function profiles_of_another_year_or_subject_are_not_offered_as_compatible(): void
    {
        $otherYear = $this->inTenant(fn () => AcademicYear::factory()->recycle($this->organization)->create());
        $otherSubject = $this->inTenant(fn () => Subject::factory()->recycle($this->organization)->create());
        $this->activeProfile('Outro ano', yearId: $otherYear->id);
        $this->activeProfile('Outra disciplina', subjectId: $otherSubject->id);

        $this->createPage()->assertInertia(fn (Assert $page) => $page
            ->where('profileRequirement.state', 'none')
            ->has('profileRequirement.profiles', 0)
            ->where('profileRequirement.sole_profile', null));
    }

    #[Test]
    public function only_a_profile_in_preparation_leads_to_making_it_available(): void
    {
        $draft = $this->draftProfile('Rascunho de Matemática');

        $this->createPage()->assertInertia(fn (Assert $page) => $page
            ->where('profileRequirement.state', 'in_preparation')
            ->where('profileRequirement.drafts.0.ulid', $draft->ulid)
            ->where('profileRequirement.drafts.0.name', 'Rascunho de Matemática')
            ->where('profileRequirement.can_manage_profiles', true)
            ->where('profileRequirement.profiles_url', '/assessment-profiles'));
    }

    #[Test]
    public function without_any_profile_the_owner_is_led_to_create_one(): void
    {
        $this->createPage()->assertInertia(fn (Assert $page) => $page
            ->where('profileRequirement.state', 'none')
            ->where('profileRequirement.can_manage_profiles', true)
            ->where('profileRequirement.create_profile_url', "/assessment-profiles/create?class={$this->class->ulid}")
            ->where('profileRequirement.who_can_manage', null));
    }

    #[Test]
    public function another_organizations_profiles_never_appear(): void
    {
        $stranger = User::factory()->create();
        $foreign = $stranger->personalOrganization();
        // Mesmo forçando o ano e a disciplina desta turma, um perfil de outra
        // organização fica do lado de fora do global scope.
        $this->activeProfile('Perfil alheio', $foreign, $this->year->id, $this->subject->id);
        $this->draftProfile('Rascunho alheio', $foreign);

        $this->createPage()->assertInertia(fn (Assert $page) => $page
            ->where('profileRequirement.state', 'none')
            ->has('profileRequirement.profiles', 0)
            ->has('profileRequirement.drafts', 0));

        $this->actingAs($this->teacher)
            ->withSession(['organization_id' => $this->organization->id])
            ->getJson("/classes/{$this->class->ulid}/profile-requirement")
            ->assertOk()
            ->assertJsonPath('state', 'none')
            ->assertJsonCount(0, 'profiles')
            ->assertJsonMissing(['name' => 'Perfil alheio'])
            ->assertJsonMissing(['name' => 'Rascunho alheio']);
    }

    #[Test]
    public function another_organizations_class_cannot_be_described(): void
    {
        // Controlo positivo: o titular lê-a.
        $this->describe($this->teacher)->assertOk()->assertJsonPath('class.ulid', $this->class->ulid);

        $stranger = User::factory()->create();

        $this->actingAs($stranger)
            ->getJson("/classes/{$this->class->ulid}/profile-requirement")
            ->assertNotFound();
    }

    #[Test]
    public function an_unauthenticated_visitor_is_refused(): void
    {
        $this->getJson("/classes/{$this->class->ulid}/profile-requirement")->assertUnauthorized();
    }

    #[Test]
    public function a_member_of_the_same_organization_who_does_not_teach_the_class_is_forbidden(): void
    {
        $member = User::factory()->create();
        $this->organization->members()->attach($member, ['joined_at' => now()]);

        $this->describe($member)->assertForbidden();
    }

    #[Test]
    public function an_observer_reads_it_without_any_action(): void
    {
        $this->activeProfile('Matemática 7.º');
        $observer = User::factory()->create();
        $this->organization->members()->attach($observer, ['joined_at' => now()]);
        $this->inTenant(fn () => $this->class->teachers()->attach($observer, ['role' => 'observer']));

        $this->describe($observer)->assertOk()
            ->assertJsonPath('state', 'compatible')
            ->assertJsonPath('can_associate', false)
            ->assertJsonPath('can_manage_profiles', false);
    }

    #[Test]
    public function the_json_tells_a_co_teacher_who_can_associate(): void
    {
        $this->activeProfile('Matemática 7.º');

        $this->describe($this->coTeacher())->assertOk()
            ->assertJsonPath('can_associate', false)
            ->assertJsonPath('can_manage_profiles', false)
            ->assertJsonPath('who_can_associate', fn (string $text) => str_contains($text, 'Ana Titular'));
    }

    #[Test]
    public function an_archived_class_is_described_as_archived_and_offers_no_association(): void
    {
        $this->activeProfile('Matemática 7.º');
        $this->inTenant(fn () => $this->class->forceFill(['archived_at' => now()])->save());

        $this->describe($this->teacher)->assertOk()
            ->assertJsonPath('archived', true)
            ->assertJsonPath('can_associate', false)
            ->assertJsonPath('who_can_associate', fn (string $text) => str_contains($text, 'arquivada'));
    }

    #[Test]
    public function a_user_with_two_organizations_only_sees_the_class_from_its_own_organization(): void
    {
        $institution = Organization::factory()->create(['type' => 'institutional']);
        $institution->members()->attach($this->teacher, ['joined_at' => now()]);

        $this->describe($this->teacher, $institution)->assertNotFound();
        $this->describe($this->teacher)->assertOk()->assertJsonPath('can_associate', true);
    }

    #[Test]
    public function without_the_profiles_module_creating_a_profile_is_not_offered(): void
    {
        // Controlo positivo: com o módulo, criar o perfil é oferecido.
        $this->describe($this->teacher)->assertOk()->assertJsonPath('can_manage_profiles', true);

        OrganizationModuleOverride::withoutGlobalScope('organization')->create([
            'organization_id' => $this->organization->id,
            'module_id' => Module::where('key', 'assessment_profiles')->firstOrFail()->id,
            'enabled' => false,
        ]);
        app(Entitlements::class)->flush();

        $this->describe($this->teacher)->assertOk()
            ->assertJsonPath('state', 'none')
            ->assertJsonPath('can_manage_profiles', false);
    }

    #[Test]
    public function drafts_of_another_subject_or_with_only_archived_versions_are_not_offered(): void
    {
        $otherSubject = $this->inTenant(fn () => Subject::factory()->recycle($this->organization)->create());
        $this->draftProfile('Ciências Naturais – 8.º Ano', subjectId: $otherSubject->id);
        $this->draftProfile('Só versões arquivadas', status: 'retired');

        $this->describe($this->teacher)->assertOk()
            ->assertJsonPath('state', 'none')
            ->assertJsonCount(0, 'drafts');
    }

    #[Test]
    public function a_co_teacher_is_told_who_can_associate_and_offered_no_action(): void
    {
        $this->activeProfile('Matemática 7.º');
        $member = $this->coTeacher();

        $this->createPage($member)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('profileRequirement.state', 'compatible')
            ->where('profileRequirement.can_associate', false)
            ->where('profileRequirement.can_manage_profiles', false)
            ->where('profileRequirement.who_can_associate', fn (string $text) => str_contains($text, 'Ana Titular')));
    }

    #[Test]
    public function a_co_teacher_cannot_associate_from_the_context(): void
    {
        $version = $this->activeProfile('Matemática 7.º');
        $member = $this->coTeacher();

        $this->actingAs($member)
            ->withSession(['organization_id' => $this->organization->id])
            ->from("/classes/{$this->class->ulid}/instruments/create")
            ->put("/classes/{$this->class->ulid}/profile", ['assessment_profile_version_id' => $version->id])
            ->assertForbidden();

        $this->assertNull(SchoolClass::withoutGlobalScopes()->find($this->class->id)->assessment_profile_version_id);
    }

    #[Test]
    public function the_titular_associates_from_the_context_and_lands_back_on_the_form(): void
    {
        $version = $this->activeProfile('Matemática 7.º');
        $createUrl = "/classes/{$this->class->ulid}/instruments/create";

        $this->actingAs($this->teacher)
            ->withSession(['organization_id' => $this->organization->id])
            ->from($createUrl)
            ->put("/classes/{$this->class->ulid}/profile", ['assessment_profile_version_id' => $version->id])
            ->assertRedirect($createUrl);

        $this->assertSame($version->id, SchoolClass::withoutGlobalScopes()->find($this->class->id)->assessment_profile_version_id);
        $this->createPage()->assertInertia(fn (Assert $page) => $page->where('profileRequirement', null));
    }

    #[Test]
    public function a_draft_profile_is_refused_by_the_existing_rule_even_from_the_context(): void
    {
        $draft = $this->draftProfile('Rascunho');
        $version = $this->inTenant(fn () => $draft->draftVersion());

        $this->actingAs($this->teacher)
            ->withSession(['organization_id' => $this->organization->id])
            ->from("/classes/{$this->class->ulid}/instruments/create")
            ->put("/classes/{$this->class->ulid}/profile", ['assessment_profile_version_id' => $version->id])
            ->assertSessionHasErrors('assessment_profile_version_id');

        $this->assertNull(SchoolClass::withoutGlobalScopes()->find($this->class->id)->assessment_profile_version_id);
    }
}
