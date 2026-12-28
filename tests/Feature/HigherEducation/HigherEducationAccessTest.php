<?php

namespace Tests\Feature\HigherEducation;

use App\Actions\Entitlements\GrantCapabilitiesDirectly;
use App\Models\AcademicYear;
use App\Models\EducationLevel;
use App\Models\Module;
use App\Models\Plan;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\ExperimentalCapabilities;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\HigherEducation\Concerns\AcceptsHigherEducationConditions;
use Tests\TestCase;

class HigherEducationAccessTest extends TestCase
{
    use AcceptsHigherEducationConditions;
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    #[Test]
    public function the_experimental_module_is_catalogued_but_is_in_no_plan(): void
    {
        $this->assertContains('higher_education', EntitlementsSeeder::moduleKeys());
        $this->assertContains('higher_education', ExperimentalCapabilities::KEYS);
        $module = Module::query()->where('key', 'higher_education')->firstOrFail();
        $this->assertSame(0, DB::table('module_plan_version')->where('module_id', $module->id)->count());
        $before = Plan::query()->withCount('versions')->pluck('versions_count', 'key')->all();
        $this->seed(EntitlementsSeeder::class);
        $this->assertSame($before, Plan::query()->withCount('versions')->pluck('versions_count', 'key')->all());
    }

    #[Test]
    public function an_organization_without_a_grant_gets_the_standard_lock_and_no_navigation_item(): void
    {
        $user = User::factory()->create(['name' => 'Docente Teste A']);
        $this->actingAs($user)->get('/superior')->assertForbidden()->assertInertia(fn ($page) => $page->component('ModuleUnavailable'));
        $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page->where('nav.sections', fn ($sections) => ! collect($sections)->flatMap(fn ($section) => $section['items'])->contains(fn ($item) => $item['key'] === 'higher-education')));
    }

    #[Test]
    public function a_grant_opens_the_index_and_navigation_item(): void
    {
        $user = User::factory()->create(['name' => 'Docente Teste B']);
        $organization = $user->personalOrganization();
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();
        app(GrantCapabilitiesDirectly::class)->handle($organization, $admin, ['higher_education'], 90, 'Piloto fictício');
        $this->acceptHigherEducationConditions($organization);
        app(Entitlements::class)->flush();
        $this->actAs($user, $organization)->get('/superior')->assertOk()->assertInertia(fn ($page) => $page->component('higher-education/Index')->has('years')->has('subjects')->where('canCreate', true));
        $this->actAs($user, $organization)->get('/dashboard')->assertInertia(fn ($page) => $page->where('nav.sections', fn ($sections) => collect($sections)->flatMap(fn ($section) => $section['items'])->contains(fn ($item) => $item['key'] === 'higher-education')));
    }

    #[Test]
    public function containing_ignores_higher_education_years(): void
    {
        [$user, $organization] = $this->personalAccount('Docente Teste C');
        $school = $this->inTenant($organization, fn () => AcademicYear::factory()->active()->create(['starts_on' => '2026-09-01', 'ends_on' => '2027-08-31', 'education_level' => EducationLevel::School, 'organization_id' => $organization->id]));
        $this->inTenant($organization, fn () => AcademicYear::factory()->create(['label' => 'Superior 2026/2027', 'starts_on' => '2026-10-01', 'ends_on' => '2027-07-31', 'education_level' => EducationLevel::Higher, 'organization_id' => $organization->id]));
        $found = $this->inTenant($organization, fn () => AcademicYear::containing('2026-11-15'));
        $this->assertSame($school->id, $found?->id);
    }
}
