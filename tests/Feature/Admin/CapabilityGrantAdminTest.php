<?php

namespace Tests\Feature\Admin;

use App\Actions\Entitlements\GenerateCapabilityVoucher;
use App\Actions\Entitlements\RedeemCapabilityVoucher;
use App\Models\AuditEvent;
use App\Models\CapabilityGrant;
use App\Models\CapabilityVoucher;
use App\Models\User;
use App\Support\Entitlements\ExperimentalCapabilities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CapabilityGrantAdminTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['is_platform_admin' => true])->save();

        return $user;
    }

    #[Test]
    public function only_platform_admins_reach_direct_grants(): void
    {
        $owner = User::factory()->create();
        $organization = $owner->personalOrganization();
        $member = User::factory()->create();
        $organization->members()->attach($member, ['joined_at' => now()]);
        $payload = ['module_keys' => ['calendar_import'], 'duration_days' => 5, 'reason' => 'Teste'];
        $this->actingAs($owner)->post("/admin/accounts/{$organization->ulid}/capability-grants", $payload)->assertForbidden();
        $this->actingAs($member)->post("/admin/accounts/{$organization->ulid}/capability-grants", $payload)->assertForbidden();
    }

    #[Test]
    public function only_platform_admins_reach_voucher_issuance(): void
    {
        $owner = User::factory()->create();
        $payload = ['label' => 'Formação', 'duration_days' => 10, 'module_keys' => ['calendar_import']];
        $this->actingAs($owner)->post('/admin/capabilities/vouchers', $payload)->assertForbidden();
        $this->assertSame(0, CapabilityVoucher::query()->count());
    }

    #[Test]
    public function direct_grant_requires_and_stores_reason_and_can_be_revoked_idempotently(): void
    {
        $admin = $this->admin();
        $organization = User::factory()->create()->personalOrganization();
        $url = "/admin/accounts/{$organization->ulid}/capability-grants";
        $this->actingAs($admin)->post($url, ['module_keys' => ['calendar_import'], 'duration_days' => 5])->assertSessionHasErrors('reason');
        $this->actingAs($admin)->post($url, ['module_keys' => ['calendar_import'], 'duration_days' => 5, 'reason' => 'Incidente acompanhado'])->assertRedirect();
        $grant = CapabilityGrant::withoutGlobalScope('organization')->sole();
        $this->assertSame('Incidente acompanhado', $grant->reason);
        $revoke = "{$url}/{$grant->ulid}/revoke";
        $this->actingAs($admin)->post($revoke)->assertRedirect();
        $first = CapabilityGrant::withoutGlobalScope('organization')->findOrFail($grant->getKey())->revoked_at;
        $this->actingAs($admin)->post($revoke)->assertRedirect();
        $current = CapabilityGrant::withoutGlobalScope('organization')->findOrFail($grant->getKey());
        $this->assertTrue($first->equalTo($current->revoked_at));
        $this->assertSame(1, AuditEvent::withoutGlobalScope('organization')->where('event', 'capability.grant_issued')->count());
        $this->assertSame(1, AuditEvent::withoutGlobalScope('organization')->where('event', 'capability.grant_revoked')->count());
    }

    #[Test]
    public function presets_and_vouchers_are_platform_only_and_audited(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post('/admin/capabilities/presets', ['key' => 'calendar-pack', 'name' => 'Calendário', 'default_duration_days' => 10, 'module_keys' => ['calendar_import']])->assertRedirect();
        $this->actingAs($admin)->post('/admin/capabilities/vouchers', ['label' => 'Formação', 'duration_days' => 10, 'module_keys' => ['calendar_import']])->assertRedirect();
        $voucher = CapabilityVoucher::query()->sole();
        $this->actingAs($admin)->post("/admin/capabilities/vouchers/{$voucher->ulid}/disable")->assertRedirect();
        foreach (['capability.preset_created', 'capability.voucher_issued', 'capability.voucher_disabled'] as $event) {
            $this->assertDatabaseHas('audit_events', ['event' => $event, 'causer_id' => $admin->getKey()]);
        }
    }

    #[Test]
    public function the_voucher_list_counts_redemptions_from_every_organization(): void
    {
        $admin = $this->admin();
        $voucher = app(GenerateCapabilityVoucher::class)->handle(operator: $admin, label: 'Formação', durationDays: 7, moduleKeys: ['calendar_import']);

        foreach (User::factory()->count(2)->create() as $redeemer) {
            app(RedeemCapabilityVoucher::class)->handle($voucher->code, $redeemer->personalOrganization(), $redeemer);
        }

        $this->actingAs(User::factory()->create())->get('/admin/capabilities')->assertForbidden();

        $this->actingAs($admin)->get('/admin/capabilities')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('admin/CapabilityVouchers')
                ->where('vouchers.0.redemptionsCount', 2)
                ->missing('vouchers.0.redemptions'));
    }

    #[Test]
    public function a_higher_education_grant_suggests_reaching_the_end_of_the_experimental_period(): void
    {
        $this->travelTo('2026-12-28 10:00:00');
        config(['lapis.higher_education.experimental_until' => '2027-08-31']);
        $admin = $this->admin();
        $organization = User::factory()->create()->personalOrganization();

        $this->actingAs($admin)->post("/admin/accounts/{$organization->ulid}/capability-grants", [
            'module_keys' => ['higher_education'], 'reason' => 'Atribuição de teste',
        ])->assertSessionHasNoErrors();

        $grant = CapabilityGrant::withoutGlobalScope('organization')->sole();
        $this->assertSame('2027-08-31 23:59:59', $grant->expires_at->timezone(config('app.timezone'))->format('Y-m-d H:i:s'));

        $this->actingAs($admin)->get("/admin/commercial/{$organization->ulid}")->assertInertia(fn (AssertableInertia $page) => $page
            ->where('capabilityDefaults.experimentalDays', 90)
            ->where('capabilityDefaults.higherEducationDays', 246)
            ->where('capabilityDefaults.higherEducationEndsOn', '31/08/2027'));
        $this->actingAs($admin)->get('/admin/capabilities')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('capabilityDefaults.higherEducationEndsOn', '31/08/2027'));
    }

    #[Test]
    public function without_an_experimental_end_date_the_indicative_duration_stays(): void
    {
        config(['lapis.higher_education.experimental_until' => null]);
        $this->assertSame(90, ExperimentalCapabilities::suggestedDays(['higher_education']));
        $this->assertNull(ExperimentalCapabilities::higherEducationEndsOn());
        $admin = $this->admin();
        foreach (['/admin/capabilities', '/admin/commercial/'.User::factory()->create()->personalOrganization()->ulid] as $url) {
            $this->actingAs($admin)->get($url)->assertInertia(fn (AssertableInertia $page) => $page
                ->where('capabilityDefaults.higherEducationDays', 90)
                ->where('capabilityDefaults.higherEducationEndsOn', null));
        }
        config(['lapis.higher_education.experimental_until' => now()->addDays(10)->toDateString()]);
        $this->assertSame(90, ExperimentalCapabilities::suggestedDays(['accompaniment']));
        $this->assertSame(10, ExperimentalCapabilities::suggestedDays(['higher_education', 'accompaniment']));
        config(['lapis.higher_education.experimental_until' => now()->addDays(300)->toDateString()]);
        $this->assertSame(300, ExperimentalCapabilities::suggestedDays(['higher_education']));
        $this->assertSame(90, ExperimentalCapabilities::suggestedDays(['higher_education', 'accompaniment']));
    }
}
