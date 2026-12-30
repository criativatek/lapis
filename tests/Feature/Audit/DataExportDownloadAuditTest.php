<?php

namespace Tests\Feature\Audit;

use App\Models\AuditEvent;
use App\Models\DataExport;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Audit\Concerns\ReadsAuditTrail;
use Tests\TestCase;

/**
 * Descarregar a exportação de dados deixa rasto — só quando o ficheiro vai
 * mesmo ser servido, e sem token, caminho ou nome de ficheiro.
 */
class DataExportDownloadAuditTest extends TestCase
{
    use ReadsAuditTrail, RefreshDatabase;

    private User $user;

    private DataExport $export;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->user = User::factory()->create();
        $this->actingAs($this->user)->withSession(['organization_id' => $this->user->personalOrganization()->id])
            ->post('/data-exports')->assertRedirect();

        $this->export = DataExport::withoutGlobalScope('organization')->where('requested_by', $this->user->id)->firstOrFail();
    }

    private function download(?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->user)
            ->withSession(['organization_id' => $this->user->personalOrganization()->id])
            ->get("/data-exports/{$this->export->ulid}");
    }

    #[Test]
    public function a_served_download_records_one_event_without_token_or_path(): void
    {
        $this->download()->assertOk();

        $row = $this->auditEvent('data_export.downloaded');

        $this->assertSame($this->user->getKey(), $row->causer_id);
        $this->assertSame($this->user->personalOrganization()->getKey(), $row->organization_id);
        $this->assertSame('DataExport', $row->subject_type);
        $this->assertSame($this->export->ulid, $row->subject_ulid);
        $this->assertNull($row->properties);
        $this->assertAuditRowHasNone($row, [(string) $this->export->disk_path, '.zip', 'Lapispro-exportacao']);
    }

    #[Test]
    public function every_served_download_is_its_own_event(): void
    {
        $this->download()->assertOk();
        $this->download()->assertOk();

        $this->assertCount(2, $this->auditEvents('data_export.downloaded'));
    }

    #[Test]
    public function a_support_session_cannot_download_the_personal_export(): void
    {
        $technician = User::factory()->create();
        $technician->forceFill(['is_platform_admin' => true, 'is_support_technician' => true])->save();

        $this->actingAs($this->user)
            ->withSession([
                'organization_id' => $this->user->personalOrganization()->id,
                'impersonator_id' => $technician->id,
            ])
            ->get("/data-exports/{$this->export->ulid}")
            ->assertForbidden();

        $this->assertNull($this->export->refresh()->downloaded_at);
        $this->assertNoAuditEvent('data_export.downloaded');

        // Fora da sessão de suporte, o professor descarrega como sempre.
        $this->flushSession();
        $this->download()->assertOk();
        $this->assertNotNull($this->export->refresh()->downloaded_at);
    }

    #[Test]
    public function a_refused_or_expired_download_records_nothing(): void
    {
        $this->download(User::factory()->create())->assertStatus(404);

        $this->export->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->download()->assertForbidden();

        $this->assertNoAuditEvent('data_export.downloaded');
    }

    #[Test]
    public function the_event_is_invisible_to_another_organization(): void
    {
        $this->download()->assertOk();

        $seen = app(CurrentOrganization::class)->runFor(
            User::factory()->create()->personalOrganization(),
            fn () => AuditEvent::where('event', 'data_export.downloaded')->count(),
        );

        $this->assertSame(0, $seen);
    }
}
