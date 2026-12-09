<?php

namespace Tests\Feature\Accompaniment;

use App\Actions\Entitlements\GrantCapabilitiesDirectly;
use App\Models\Accompaniment;
use App\Models\AuditEvent;
use App\Models\CapabilityGrant;
use App\Models\DataExport;
use App\Models\Organization;
use App\Models\TimetableActivitySession;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * A CONCESSÃO EXPERIMENTAL do Acompanhamento (decisão de 2026-12-09): 90 dias
 * indicativos, renovável a partir do fim atual e revogável já, auditada como as
 * restantes atribuições. Quando termina, nada pedagógico se apaga: a área fecha
 * (`Locked`, ADR-0015) e os dados continuam sujeitos à exportação, ao
 * encerramento e à conservação normais. Os planos não mudam.
 *
 * SÓ DADOS FICTÍCIOS.
 */
class AccompanimentGrantTest extends TestCase
{
    use BuildsSupportFixtures;
    use RefreshDatabase;

    private User $admin;

    private User $teacher;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->freezeToday();

        $this->admin = User::factory()->create();
        $this->admin->forceFill(['is_platform_admin' => true])->save();

        // Uma conta pessoal SEM override: o acesso vem só da atribuição.
        $this->teacher = User::factory()->create(['name' => 'Professora Experimental Fictícia']);
        $this->organization = $this->teacher->personalOrganization();
    }

    private function grantsUrl(): string
    {
        return "/admin/accounts/{$this->organization->ulid}/capability-grants";
    }

    private function onlyGrant(): CapabilityGrant
    {
        return CapabilityGrant::withoutGlobalScope('organization')->where('organization_id', $this->organization->id)->sole();
    }

    private function grants(): Collection
    {
        return CapabilityGrant::withoutGlobalScope('organization')->where('organization_id', $this->organization->id)->orderBy('starts_at')->get();
    }

    private function areaStatus(): int
    {
        app(Entitlements::class)->flush();

        return $this->actAs($this->teacher, $this->organization)->get('/acompanhamento')->status();
    }

    #[Test]
    public function granting_the_accompaniment_without_a_duration_defaults_to_90_days(): void
    {
        $this->actingAs($this->admin)->post($this->grantsUrl(), ['module_keys' => ['accompaniment'], 'reason' => 'Piloto com colaboradores'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $grant = $this->onlyGrant();
        $this->assertSame(90, (int) round($grant->starts_at->diffInDays($grant->expires_at)));
        $this->assertSame(200, $this->areaStatus());
    }

    #[Test]
    public function other_capabilities_still_require_a_duration(): void
    {
        $this->actingAs($this->admin)->post($this->grantsUrl(), ['module_keys' => ['calendar_import'], 'reason' => 'Formação'])
            ->assertSessionHasErrors('duration_days');
    }

    #[Test]
    public function the_account_page_offers_the_experimental_default_to_the_admin(): void
    {
        $this->actingAs($this->admin)->get("/admin/commercial/{$this->organization->ulid}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('capabilityDefaults.experimentalKeys', ['accompaniment'])
                ->where('capabilityDefaults.experimentalDays', 90));
    }

    #[Test]
    public function renewing_extends_from_the_current_end_and_is_audited(): void
    {
        $this->actingAs($this->admin)->post($this->grantsUrl(), ['module_keys' => ['accompaniment'], 'reason' => 'Piloto'])->assertRedirect();
        $first = $this->onlyGrant();

        $this->actingAs($this->admin)->post("{$this->grantsUrl()}/{$first->ulid}/renew")->assertSessionHasNoErrors()->assertRedirect();
        $this->actingAs($this->admin)->post("{$this->grantsUrl()}/{$first->ulid}/renew")->assertSessionHasNoErrors()->assertRedirect();

        [$original, $second, $third] = $this->grants()->all();
        $this->assertTrue($second->starts_at->equalTo($original->expires_at), 'A renovação começa no fim da atribuição atual.');
        $this->assertTrue($third->starts_at->equalTo($second->expires_at), 'Renovar outra vez prolonga a partir do fim da renovação agendada.');
        $this->assertSame(90, (int) round($third->starts_at->diffInDays($third->expires_at)));
        $this->assertSame(['accompaniment'], $third->modules()->pluck('key')->all());
        $this->assertSame(2, AuditEvent::withoutGlobalScope('organization')->where('event', 'capability.grant_renewed')->count());

        // Coberto sem buracos até ao fim da segunda renovação, e fechado depois.
        $this->travelTo(Carbon::parse('2026-10-15 10:00:00')->addDays(200));
        $this->assertSame(200, $this->areaStatus());
        $this->travelTo(Carbon::parse('2026-10-15 10:00:00')->addDays(271));
        $this->assertSame(403, $this->areaStatus());
    }

    #[Test]
    public function an_expired_grant_renews_from_now_and_a_revoked_one_does_not_renew(): void
    {
        app(GrantCapabilitiesDirectly::class)->handle($this->organization, $this->admin, ['accompaniment'], 10, 'Piloto curto');
        $grant = $this->onlyGrant();

        $this->travelTo(Carbon::parse('2026-11-01 10:00:00'));
        $this->assertSame(403, $this->areaStatus());

        $this->actingAs($this->admin)->post("{$this->grantsUrl()}/{$grant->ulid}/renew", ['duration_days' => 30])->assertRedirect();
        $renewal = $this->grants()->last();
        $this->assertTrue($renewal->starts_at->equalTo(Carbon::now()));
        $this->assertSame(200, $this->areaStatus());

        $this->actingAs($this->admin)->post("{$this->grantsUrl()}/{$renewal->ulid}/revoke")->assertRedirect();
        $this->actingAs($this->admin)->post("{$this->grantsUrl()}/{$renewal->ulid}/renew")->assertSessionHasErrors('grant');
        $this->assertCount(2, $this->grants());
    }

    #[Test]
    public function revoking_ends_access_now_together_with_the_scheduled_renewals(): void
    {
        $this->actingAs($this->admin)->post($this->grantsUrl(), ['module_keys' => ['accompaniment'], 'reason' => 'Piloto'])->assertRedirect();
        $first = $this->onlyGrant();
        $this->actingAs($this->admin)->post("{$this->grantsUrl()}/{$first->ulid}/renew")->assertRedirect();

        $this->actingAs($this->admin)->post("{$this->grantsUrl()}/{$first->ulid}/revoke")->assertRedirect();

        $this->assertSame(0, $this->grants()->whereNull('revoked_at')->count(), 'A renovação agendada também termina.');
        $this->assertSame(2, AuditEvent::withoutGlobalScope('organization')->where('event', 'capability.grant_revoked')->count());
        $this->assertSame(403, $this->areaStatus());
    }

    #[Test]
    public function only_platform_admins_renew(): void
    {
        app(GrantCapabilitiesDirectly::class)->handle($this->organization, $this->admin, ['accompaniment'], 90, 'Piloto');
        $grant = $this->onlyGrant();

        $this->actingAs($this->teacher)->post("{$this->grantsUrl()}/{$grant->ulid}/renew")->assertForbidden();
        $this->assertCount(1, $this->grants());
    }

    #[Test]
    public function when_the_grant_expires_nothing_pedagogical_is_deleted_and_the_export_still_carries_it(): void
    {
        app(GrantCapabilitiesDirectly::class)->handle($this->organization, $this->admin, ['accompaniment'], 90, 'Piloto');

        $student = $this->unenrolled($this->organization, 'Aluno Fictício Experimental');
        $accompaniment = $this->accompany($this->organization, $student, $this->teacher, $this->teacher, ['purpose' => 'FINALIDADE-EXPERIMENTAL']);
        $support = $this->support($this->teacher, $this->organization);
        $this->join($this->organization, $support, $student);
        $this->saveSession($this->teacher, $this->organization, $support, '2026-10-13', 'done', [
            'participants' => [['student' => $student->ulid, 'observation' => 'OBS-EXPERIMENTAL']],
        ])->assertSessionHasNoErrors();

        // Passa o fim da concessão: a área fecha; nada se apaga.
        $this->travelTo(Carbon::parse('2027-01-20 10:00:00'));
        $this->assertSame(403, $this->areaStatus());
        $this->actAs($this->teacher, $this->organization)->get("/acompanhamento/alunos/{$student->ulid}")->assertForbidden();

        $this->inTenant($this->organization, function () use ($accompaniment): void {
            $this->assertSame('FINALIDADE-EXPERIMENTAL', Accompaniment::query()->findOrFail($accompaniment->id)->purpose);
            $this->assertSame(1, TimetableActivitySession::query()->count());
        });

        // A exportação (portabilidade, sem módulo) continua a levar o acompanhamento.
        $this->actAs($this->teacher, $this->organization)->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $this->teacher->id)->latest('id')->firstOrFail();

        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path($export->disk_path)));
        $json = json_decode((string) $zip->getFromName('backup-lapis.json'), true);
        $zip->close();

        $this->assertSame(['FINALIDADE-EXPERIMENTAL'], array_column($json['accompaniments'], 'purpose'));
    }
}
