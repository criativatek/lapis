<?php

namespace Tests\Feature\Dashboard;

use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\AssessmentProfileVersion;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentItemScore;
use App\Models\Subject;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * E12 — configuração inicial: o que o Painel mostra a quem não é o responsável
 * da organização, e o que conta como «já começou» numa instituição.
 */
class InitialSetupTest extends TestCase
{
    use RefreshDatabase;

    private function inTenant(Organization $organization, callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($organization, $callback);
    }

    // ------------------------------------------------------ 2. CTAs por permissão

    #[Test]
    public function a_member_who_cannot_create_the_structure_is_told_whom_to_ask_instead_of_getting_buttons(): void
    {
        $owner = User::factory()->create();
        $organization = $owner->personalOrganization();
        $member = User::factory()->create();
        $organization->members()->attach($member, ['joined_at' => now()]);
        $session = ['organization_id' => $organization->id];

        // Sem ano letivo: nada para criar.
        $this->withSession($session)->actingAs($member)->get(route('dashboard'))->assertInertia(
            fn (Assert $page) => $page
                // Não é um passo que lhe caiba: nunca o «próximo passo» dele.
                ->where('readiness.items.0.is_next', false)
                ->where('readiness.items.0.can_act', false)
                ->where('readiness.items.0.cta', null)
                ->where('readiness.items.0.description', 'Ainda não há um ano letivo ativo. Peça ao responsável da organização que o crie ou ative.'),
        );

        // Um ano ainda em rascunho: ativá-lo também é do responsável.
        $this->inTenant($organization, fn () => AcademicYear::factory()->recycle($organization)->create());

        $this->withSession($session)->actingAs($member)->get(route('dashboard'))->assertInertia(
            fn (Assert $page) => $page
                ->where('readiness.items.0.cta', null)
                ->where('readiness.items.0.description', 'Ainda não há um ano letivo ativo. Peça ao responsável da organização que o crie ou ative.'),
        );

        // Ano ativo, sem disciplinas.
        $this->inTenant($organization, fn () => AcademicYear::query()->update(['status' => 'active']));

        $this->withSession($session)->actingAs($member)->get(route('dashboard'))->assertInertia(
            fn (Assert $page) => $page
                ->where('readiness.items.1.is_next', false)
                ->where('readiness.items.1.can_act', false)
                ->where('readiness.items.1.cta', null)
                ->where('readiness.items.1.description', 'Ainda não existem disciplinas. Peça ao responsável da organização que as adicione.'),
        );

        // Com disciplinas, falta o perfil.
        $this->inTenant($organization, fn () => Subject::factory()->recycle($organization)->create());

        $this->withSession($session)->actingAs($member)->get(route('dashboard'))->assertInertia(
            fn (Assert $page) => $page
                ->where('readiness.items.3.is_next', false)
                ->where('readiness.items.3.can_act', false)
                ->where('readiness.items.3.cta', null)
                ->where('readiness.items.3.description', 'Ainda não existe um perfil para este ano. Peça ao responsável da organização que o crie ou reutilize.'),
        );
    }

    #[Test]
    public function the_owner_keeps_every_button(): void
    {
        $owner = User::factory()->create();
        $organization = $owner->personalOrganization();

        $this->actingAs($owner)->get(route('dashboard'))->assertInertia(
            fn (Assert $page) => $page
                ->where('readiness.items.0.cta.label', 'Criar ano letivo')
                ->where('readiness.items.0.description', 'Crie ou ative o ano letivo.'),
        );

        $this->inTenant($organization, fn () => AcademicYear::factory()->recycle($organization)->create());

        $this->actingAs($owner)->get(route('dashboard'))->assertInertia(
            fn (Assert $page) => $page->where('readiness.items.0.cta.label', 'Ativar ano letivo'),
        );

        $this->inTenant($organization, fn () => AcademicYear::query()->update(['status' => 'active']));

        $this->actingAs($owner)->get(route('dashboard'))->assertInertia(
            fn (Assert $page) => $page
                ->where('readiness.items.1.cta.label', 'Configurar disciplinas')
                ->where('readiness.items.1.cta.href', route('subjects.index')),
        );

        $this->inTenant($organization, fn () => Subject::factory()->recycle($organization)->create());

        $this->actingAs($owner)->get(route('dashboard'))->assertInertia(
            fn (Assert $page) => $page->where('readiness.items.2.cta.label', 'Criar turma'),
        );
    }

    #[Test]
    public function a_profile_still_in_preparation_does_not_complete_the_profile_step(): void
    {
        $owner = User::factory()->create();
        $organization = $owner->personalOrganization();

        $profile = $this->inTenant($organization, function () use ($organization, $owner): AssessmentProfile {
            $year = AcademicYear::factory()->recycle($organization)->active()->create();
            $subject = Subject::factory()->recycle($organization)->create();

            $profile = AssessmentProfile::factory()->recycle($organization)->create(['academic_year_id' => $year->id, 'subject_id' => $subject->id]);
            // Com a turma criada, o perfil passa a ser o próximo passo.
            $class = SchoolClass::factory()->recycle($organization)->create(['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'assessment_profile_version_id' => null]);
            $class->teachers()->attach($owner, ['role' => 'owner']);

            return $profile;
        });

        $this->assertNull($profile->current_version_id);

        $this->actingAs($owner)->get(route('dashboard'))->assertInertia(
            fn (Assert $page) => $page
                ->where('readiness.items.3.completed', false)
                ->where('readiness.items.3.is_next', true)
                ->where('readiness.items.3.description', 'Já existe um perfil para este ano, mas ainda está em preparação. Torne-o disponível para o poder usar nas turmas.')
                ->where('readiness.items.3.cta.label', 'Tornar perfil disponível')
                ->where('readiness.items.3.cta.href', route('assessment-profiles.index')),
        );

        // Um membro que não gere perfis é remetido ao responsável, sem botão.
        $member = User::factory()->create();
        $organization->members()->attach($member, ['joined_at' => now()]);
        $this->withSession(['organization_id' => $organization->id])->actingAs($member)->get(route('dashboard'))->assertInertia(
            fn (Assert $page) => $page
                ->where('readiness.items.3.cta', null)
                ->where('readiness.items.3.description', 'Já existe um perfil para este ano, mas ainda está em preparação. Peça ao responsável da organização que o torne disponível.'),
        );

        // Com versão disponível, o passo fica concluído.
        $this->inTenant($organization, function () use ($organization, $profile): void {
            $version = AssessmentProfileVersion::factory()->recycle($organization)->create(['assessment_profile_id' => $profile->id, 'status' => 'active']);
            $profile->forceFill(['current_version_id' => $version->id])->save();
        });

        $this->actingAs($owner)->get(route('dashboard'))->assertInertia(
            fn (Assert $page) => $page
                ->where('readiness.items.3.completed', true)
                ->where('readiness.items.3.description', 'Já existe um perfil disponível para este ano.'),
        );
    }

    #[Test]
    public function the_class_page_says_whether_profiles_are_in_preparation_and_who_can_manage_them(): void
    {
        $owner = User::factory()->create();
        $organization = $owner->personalOrganization();

        $class = $this->inTenant($organization, function () use ($organization, $owner): SchoolClass {
            $year = AcademicYear::factory()->recycle($organization)->active()->create();
            $subject = Subject::factory()->recycle($organization)->create();
            AssessmentProfile::factory()->recycle($organization)->create(['academic_year_id' => $year->id, 'subject_id' => $subject->id]);
            $class = SchoolClass::factory()->recycle($organization)->create(['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'assessment_profile_version_id' => null]);
            $class->teachers()->attach($owner, ['role' => 'owner']);

            return $class;
        });

        $this->actingAs($owner)->get("/classes/{$class->ulid}")->assertInertia(
            fn (Assert $page) => $page
                ->where('availableProfiles', [])
                ->where('profilesInPreparation', true)
                ->where('canManageProfiles', true),
        );
    }

    // --------------------------------------- 7. «primeiros passos» do próprio professor

    #[Test]
    public function in_an_institution_the_first_steps_only_count_the_teachers_own_classes(): void
    {
        $this->seed(EntitlementsSeeder::class);

        $head = User::factory()->create();
        $organization = Organization::factory()->institutional()->create(['owner_id' => $head->getKey()]);
        OrganizationSubscription::withoutGlobalScope('organization')->create([
            'organization_id' => $organization->id,
            'plan_id' => Plan::where('key', 'institutional')->firstOrFail()->getKey(),
            'status' => SubscriptionStatus::Active,
            'starts_at' => Carbon::parse('2026-01-01 00:00:00'),
        ]);
        app(Entitlements::class)->flush();

        $busy = User::factory()->create();
        $newcomer = User::factory()->create();
        foreach ([$head, $busy, $newcomer] as $user) {
            DB::table('organization_memberships')->insertOrIgnore([
                'organization_id' => $organization->id, 'user_id' => $user->getKey(), 'joined_at' => now()->subDay(),
            ]);
        }

        $this->inTenant($organization, function () use ($organization, $busy, $newcomer): void {
            $year = AcademicYear::factory()->recycle($organization)->active()->create();
            $subject = Subject::factory()->recycle($organization)->create();
            $class = SchoolClass::factory()->recycle($organization)->create(['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => '7.º A']);
            $class->teachers()->attach($busy, ['role' => 'owner']);
            $enrollment = Enrollment::factory()->recycle($organization)->create([
                'class_id' => $class->id,
                'student_id' => Student::factory()->recycle($organization)->create()->id,
                'status' => 'active',
            ]);
            $instrument = Instrument::factory()->recycle($organization)->create(['class_id' => $class->id]);
            $item = InstrumentItem::factory()->recycle($organization)->create(['instrument_id' => $instrument->id]);
            StudentItemScore::factory()->recycle($organization)->create([
                'instrument_id' => $instrument->id,
                'instrument_item_id' => $item->id,
                'enrollment_id' => $enrollment->id,
            ]);

            // O recém-chegado tem uma turma sua, ainda vazia.
            $own = SchoolClass::factory()->recycle($organization)->create(['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => '7.º B']);
            $own->teachers()->attach($newcomer, ['role' => 'owner']);
        });

        $session = ['organization_id' => $organization->id];

        $this->withSession($session)->actingAs($busy)->get(route('dashboard'))->assertInertia(
            fn (Assert $page) => $page
                ->where('firstSteps.items.1.completed', true)
                ->where('firstSteps.items.2.completed', true)
                ->where('firstSteps.items.3.completed', true),
        );

        // O que o colega fez não é «começar» para quem acabou de chegar.
        $this->withSession($session)->actingAs($newcomer)->get(route('dashboard'))->assertInertia(
            fn (Assert $page) => $page
                ->where('firstSteps.items.1.completed', false)
                ->where('firstSteps.items.2.completed', false)
                ->where('firstSteps.items.3.completed', false),
        );
    }

    #[Test]
    public function a_personal_account_keeps_reading_the_whole_organization(): void
    {
        $teacher = User::factory()->create();
        $organization = $teacher->personalOrganization();

        // Um instrumento numa turma sem professor associado: continua a contar na conta pessoal.
        $this->inTenant($organization, function () use ($organization): void {
            $year = AcademicYear::factory()->recycle($organization)->active()->create();
            $subject = Subject::factory()->recycle($organization)->create();
            $class = SchoolClass::factory()->recycle($organization)->create(['academic_year_id' => $year->id, 'subject_id' => $subject->id]);
            Instrument::factory()->recycle($organization)->create(['class_id' => $class->id]);
        });

        $this->actingAs($teacher)->get(route('dashboard'))->assertInertia(
            fn (Assert $page) => $page->where('firstSteps.items.2.completed', true),
        );
    }
}
