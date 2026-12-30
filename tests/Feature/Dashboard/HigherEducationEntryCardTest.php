<?php

namespace Tests\Feature\Dashboard;

use App\Actions\Entitlements\GrantCapabilitiesDirectly;
use App\Http\Controllers\DashboardController;
use App\Models\AcademicYear;
use App\Models\CapabilityGrant;
use App\Models\EducationLevel;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\TeachingLevels;
use App\Models\User;
use App\Support\Entitlements\AccessState;
use App\Support\Entitlements\Entitlements;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\HigherEducation\Concerns\AcceptsHigherEducationConditions;
use Tests\TestCase;

/**
 * O cartão «As suas unidades curriculares ficam no Ensino Superior» no topo do Painel da escola:
 * só para quem tem o Ensino Superior e ainda não tem turmas da escola. Sem o módulo, o Painel não
 * ganha nem perde nada.
 */
class HigherEducationEntryCardTest extends TestCase
{
    use AcceptsHigherEducationConditions;
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private User $teacher;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(EntitlementsSeeder::class);
        $this->withoutVite();
        [$this->teacher, $this->organization] = $this->personalAccount('Docente Fictícia do Painel');
    }

    private function grantHigherEducation(Organization $organization): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();
        app(GrantCapabilitiesDirectly::class)->handle($organization, $admin, ['higher_education'], 90, 'Piloto fictício');
        app(Entitlements::class)->flush();
    }

    private function schoolClassFor(User $teacher, Organization $organization): void
    {
        $this->inTenant($organization, function () use ($teacher, $organization): void {
            $class = SchoolClass::factory()->recycle($organization)->create([
                'academic_year_id' => AcademicYear::factory()->recycle($organization)->create()->id,
                'subject_id' => Subject::factory()->recycle($organization)->create()->id,
            ]);
            $class->teachers()->attach($teacher->id, ['role' => 'owner']);
        });
    }

    #[Test]
    public function without_the_module_the_dashboard_has_no_card_and_keeps_its_next_step(): void
    {
        $this->actAs($this->teacher, $this->organization)->get(route('dashboard'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Dashboard')
                ->missing('higherEducationEntry')
                ->missing('higherEducation')
                // O mesmo «próximo passo» de sempre: criar o ano letivo da escola.
                ->where('readiness.items.0.id', 'academic_year')
                ->where('readiness.items.0.is_next', true)
                ->where('readiness.items.0.cta.label', 'Criar ano letivo'));
    }

    #[Test]
    public function with_the_module_and_no_school_classes_the_card_leads_to_higher_education(): void
    {
        $this->grantHigherEducation($this->organization);

        $this->actAs($this->teacher, $this->organization)->get(route('dashboard'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('higherEducationEntry.href', '/superior')
                ->where('higherEducationEntry.units', 0)
                // Os passos da escola continuam lá, por baixo, para quem também lá leciona.
                ->where('readiness.items.0.cta.label', 'Criar ano letivo'));
    }

    #[Test]
    public function the_card_counts_the_units_already_created_in_higher_education(): void
    {
        $this->grantHigherEducation($this->organization);
        $this->acceptHigherEducationConditions($this->organization);
        $this->actAs($this->teacher, $this->organization);
        $this->post('/superior/anos', ['label' => '2026/2027', 'starts_on' => '2026-09-01', 'ends_on' => '2027-08-31'])->assertSessionHasNoErrors();
        $year = AcademicYear::query()->withoutGlobalScopes()->forHigherEducation()->sole();
        $this->post('/superior/unidades', ['academic_year' => $year->ulid, 'name' => 'Unidade Fictícia', 'code' => '', 'label' => '1.º semestre'])->assertSessionHasNoErrors();

        $this->get(route('dashboard'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('higherEducationEntry.units', 1));
    }

    #[Test]
    public function a_teacher_with_a_school_class_does_not_see_the_card(): void
    {
        $this->grantHigherEducation($this->organization);
        $this->schoolClassFor($this->teacher, $this->organization);

        $this->actAs($this->teacher, $this->organization)->get(route('dashboard'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('higherEducationEntry'));
    }

    #[Test]
    public function never_during_a_technical_support_session(): void
    {
        $this->grantHigherEducation($this->organization);

        $this->actAs($this->teacher, $this->organization)->withSession(['organization_id' => $this->organization->id, 'impersonator_id' => User::factory()->create()->id])
            ->get(route('dashboard'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('higherEducationEntry'));
    }

    #[Test]
    public function not_for_someone_who_said_they_only_teach_at_school(): void
    {
        $this->grantHigherEducation($this->organization);
        $this->teacher->forceFill(['teaching_levels' => TeachingLevels::School])->save();

        $this->actAs($this->teacher, $this->organization)->get(route('dashboard'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('higherEducationEntry'));
    }

    #[Test]
    public function also_teaching_at_school_dismisses_the_card_for_the_session_only(): void
    {
        $this->grantHigherEducation($this->organization);
        $this->actAs($this->teacher, $this->organization);

        $this->post(route('dashboard.higher-education-entry.dismiss'))->assertRedirect(route('dashboard'));
        $this->assertTrue(session(DashboardController::HIGHER_EDUCATION_ENTRY_DISMISSED));
        $this->get(route('dashboard'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('higherEducationEntry'));

        // Só na sessão: nada se grava na conta, e uma sessão nova volta a mostrar o cartão.
        $this->assertNull($this->teacher->refresh()->teaching_levels);
        $this->flushSession();
        $this->actAs($this->teacher, $this->organization)->get(route('dashboard'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->has('higherEducationEntry'));
    }

    #[Test]
    public function in_an_institution_only_someone_who_can_create_or_already_has_units_sees_it(): void
    {
        $head = User::factory()->create(['name' => 'Responsável Fictício']);
        $member = User::factory()->create(['name' => 'Membro Fictício']);
        $colleague = User::factory()->create(['name' => 'Colega Fictício']);
        $institution = $this->institution($head, [$member, $colleague]);
        $this->grantHigherEducation($institution);
        $this->schoolClassFor($colleague, $institution);

        // O responsável, sem turmas da escola, cria anos e unidades: o cartão leva-o a algum lado.
        $this->actAs($head, $institution)->get(route('dashboard'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('higherEducationEntry.href', '/superior')->where('higherEducationEntry.units', 0));
        // Um membro que não é o responsável e ainda não tem unidades acabaria num ecrã vazio: sem cartão.
        $this->actAs($member, $institution)->get(route('dashboard'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('higherEducationEntry'));
        // Quem tem turmas da escola nunca o vê.
        $this->actAs($colleague, $institution)->get(route('dashboard'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('higherEducationEntry'));
    }

    #[Test]
    public function an_account_only_for_consultation_or_in_conclusion_sees_it_only_with_units(): void
    {
        $this->grantHigherEducation($this->organization);
        $this->acceptHigherEducationConditions($this->organization);

        // Em conclusão (acesso terminado, período de conclusão a correr): não se cria.
        config(['lapis.higher_education.conclusion_days' => 7]);
        // A concessão é imutável pelo modelo: o fim do acesso escreve-se direto, como nos ensaios da conclusão.
        CapabilityGrant::query()->withoutGlobalScope('organization')->toBase()
            ->where('organization_id', $this->organization->id)->update(['starts_at' => now()->subDays(2), 'expires_at' => now()->subDay()]);
        app(Entitlements::class)->flush();
        $this->assertSame(AccessState::Concluding, app(Entitlements::class)->accessStateFor($this->organization, 'higher_education'));
        $this->actAs($this->teacher, $this->organization)->get(route('dashboard'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('higherEducationEntry'));

        // Só de consulta, sem unidades: sem cartão.
        config(['lapis.higher_education.conclusion_days' => 0]);
        app(Entitlements::class)->flush();
        $this->assertSame(AccessState::ReadOnly, app(Entitlements::class)->accessStateFor($this->organization, 'higher_education'));
        $this->get(route('dashboard'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('higherEducationEntry'));

        // Só de consulta, com uma unidade: o cartão leva-a lá, para consultar e exportar.
        $this->inTenant($this->organization, function (): void {
            $year = AcademicYear::factory()->recycle($this->organization)->create(['education_level' => EducationLevel::Higher, 'label' => '2026/2027']);
            $unit = SchoolClass::factory()->recycle($this->organization)->create([
                'academic_year_id' => $year->id,
                'subject_id' => Subject::factory()->recycle($this->organization)->create()->id,
                'grade_level' => null,
            ]);
            $unit->teachers()->attach($this->teacher->id, ['role' => 'owner']);
        });
        $this->get(route('dashboard'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('higherEducationEntry.units', 1));
    }

    #[Test]
    public function the_dismissal_is_refused_during_a_technical_support_session(): void
    {
        $this->grantHigherEducation($this->organization);

        $this->actAs($this->teacher, $this->organization)->withSession(['organization_id' => $this->organization->id, 'impersonator_id' => User::factory()->create()->id])
            ->post(route('dashboard.higher-education-entry.dismiss'))->assertForbidden();
        $this->assertNull(session(DashboardController::HIGHER_EDUCATION_ENTRY_DISMISSED));
    }

    #[Test]
    public function the_subject_of_a_higher_education_unit_does_not_complete_the_school_subjects_step(): void
    {
        $this->grantHigherEducation($this->organization);
        $this->acceptHigherEducationConditions($this->organization);
        $this->actAs($this->teacher, $this->organization);
        $this->post('/superior/anos', ['label' => '2026/2027', 'starts_on' => '2026-09-01', 'ends_on' => '2027-08-31'])->assertSessionHasNoErrors();
        $year = AcademicYear::query()->withoutGlobalScopes()->forHigherEducation()->sole();
        $this->post('/superior/unidades', ['academic_year' => $year->ulid, 'name' => 'Unidade Fictícia', 'code' => '', 'label' => '1.º semestre'])->assertSessionHasNoErrors();

        $this->get(route('dashboard'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('readiness.items.1.id', 'subjects')
            ->where('readiness.items.1.completed', false));
    }
}
