<?php

namespace Tests\Feature\Accompaniment;

use App\Actions\Entitlements\GrantCapabilitiesDirectly;
use App\Models\Module;
use App\Models\OrganizationModuleOverride;
use App\Models\Plan;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * A chave de módulo `accompaniment` (E13, D12): existe no catálogo, NÃO está em
 * nenhum plano, e abre-se a organizações selecionadas pelos mecanismos de
 * concessão que já existem (override da organização; concessão temporária,
 * ADR-0015). Os planos, os preços e as versões de plano não mudam.
 */
class AccompanimentModuleTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    #[Test]
    public function the_key_is_in_the_catalogue_but_in_no_plan_version(): void
    {
        $this->assertContains('accompaniment', EntitlementsSeeder::moduleKeys());

        $module = Module::where('key', 'accompaniment')->firstOrFail();

        $this->assertSame(0, DB::table('module_plan_version')->where('module_id', $module->id)->count());
    }

    #[Test]
    public function seeding_again_publishes_no_new_plan_version(): void
    {
        $before = Plan::query()->withCount('versions')->orderBy('id')->get()->pluck('versions_count', 'key')->all();

        $this->seed(EntitlementsSeeder::class);

        $this->assertSame($before, Plan::query()->withCount('versions')->orderBy('id')->get()->pluck('versions_count', 'key')->all());
    }

    #[Test]
    public function an_organization_without_a_grant_gets_the_standard_locked_answer_and_no_menu_entry(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/acompanhamento')->assertForbidden()
            ->assertInertia(fn ($page) => $page->component('ModuleUnavailable')->where('experimental', true));

        $this->actingAs($user)->post('/acompanhamento', ['mode' => 'new', 'identification_kind' => 'pseudonym', 'responsibility' => 'tutoring'])->assertForbidden();
        $this->actingAs($user)->get('/acompanhamento/medidas')->assertForbidden();

        $this->actingAs($user)->get('/dashboard')->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('nav.sections', fn ($sections) => ! collect($sections)->flatMap(fn ($section) => $section['items'])->contains(fn ($item) => $item['key'] === 'accompaniment'))
                ->where('modules', fn ($modules) => ! collect($modules)->contains('accompaniment')));
    }

    #[Test]
    public function an_organization_with_the_override_sees_the_area_and_the_menu_entry(): void
    {
        [$user, $organization] = $this->personalAccount();

        $this->actAs($user, $organization)->get('/acompanhamento')->assertOk()
            ->assertInertia(fn ($page) => $page->component('accompaniment/Overview'));

        $this->actAs($user, $organization)->get('/acompanhamento/alunos')->assertOk()
            ->assertInertia(fn ($page) => $page->component('accompaniment/Index'));

        $this->actAs($user, $organization)->get('/dashboard')->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('nav.sections', fn ($sections) => collect($sections)->flatMap(fn ($section) => $section['items'])->contains(fn ($item) => $item['key'] === 'accompaniment' && $item['label'] === 'EE/Inclusão'))
                ->where('modules', fn ($modules) => collect($modules)->contains('accompaniment')));
    }

    #[Test]
    public function a_disabled_override_is_a_lock_even_over_a_temporary_grant(): void
    {
        [$user, $organization] = $this->personalAccount();
        $operator = User::factory()->create();
        $operator->forceFill(['is_platform_admin' => true])->save();
        app(GrantCapabilitiesDirectly::class)->handle($organization, $operator, ['accompaniment'], 10, 'Piloto');

        // An explicit, in-force `enabled = false` override is a lock that wins over every grant (ADR-0015).
        OrganizationModuleOverride::withoutGlobalScope('organization')
            ->where('organization_id', $organization->id)->update(['enabled' => false]);
        app(Entitlements::class)->flush();

        $this->actAs($user, $organization)->get('/acompanhamento')->assertForbidden();
    }

    #[Test]
    public function a_temporary_capability_grant_opens_the_area_and_expires(): void
    {
        $this->freezeToday();
        $operator = User::factory()->create();
        $operator->forceFill(['is_platform_admin' => true])->save();
        $user = User::factory()->create();
        $organization = $user->personalOrganization();

        $this->actAs($user, $organization)->get('/acompanhamento')->assertForbidden();

        app(GrantCapabilitiesDirectly::class)->handle($organization, $operator, ['accompaniment'], 10, 'Piloto com colaboradores');

        $this->actAs($user, $organization)->get('/acompanhamento')->assertOk();

        $this->freezeToday('2026-11-01');
        app(Entitlements::class)->flush();

        $this->actAs($user, $organization)->get('/acompanhamento')->assertForbidden();
    }

    #[Test]
    public function the_module_gate_also_closes_what_a_lapsed_grant_leaves_behind(): void
    {
        [$user, $organization] = $this->personalAccount();
        $class = $this->makeClass($organization, '7.º A', [$user->id => 'owner']);
        $student = $this->enrolled($organization, $class, 'Aluno Fictício Módulo');
        $this->accompany($organization, $student, $user, $user, ['shared_note' => 'NOTA-QUE-NAO-SAI']);
        $enrollment = $this->inTenant($organization, fn () => $student->enrollments()->firstOrFail());

        OrganizationModuleOverride::withoutGlobalScope('organization')->where('organization_id', $organization->id)->delete();
        app(Entitlements::class)->flush();

        // The data stays; nothing of it is served once the area is not granted.
        $this->actAs($user, $organization)->get("/acompanhamento/alunos/{$student->ulid}")->assertForbidden();
        $this->actAs($user, $organization)->get("/classes/{$class->ulid}/evolucao/{$enrollment->ulid}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->missing('accompaniments'));
        $this->actAs($user, $organization)->get('/students')->assertInertia(fn ($page) => $page->missing('students.data.0.origins'));
    }
}
