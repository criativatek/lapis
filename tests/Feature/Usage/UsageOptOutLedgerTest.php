<?php

namespace Tests\Feature\Usage;

use App\Actions\DataExports\GenerateDataExport;
use App\Actions\Usage\SetUsageOptOut;
use App\Models\DataImport;
use App\Models\DataImportStatus;
use App\Models\SchoolClass;
use App\Models\UsageDailyRollup;
use App\Models\UsageEvent;
use App\Models\UsageUserState;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use App\Support\Usage\OptOutLedger;
use App\Support\Usage\UsageEventType;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\Feature\Usage\Insights\InsightsTestCase;

/**
 * O registo da oposição FORA da base de dados e o comando que a reaplica depois
 * de se repor uma cópia da base (docs/usage-insights.md, «Repor uma cópia da base
 * de dados»). Todas as pessoas são fictícias.
 */
class UsageOptOutLedgerTest extends InsightsTestCase
{
    use SubscribesOrganizations;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->teacher = $this->person('Professora');
    }

    private function seedMetrics(User $user): void
    {
        $this->seedUsageEvent($user->id, $user->personalOrganization()->id, '2026-10-10', UsageEventType::FeatureViewed, ['feature' => 'lessons']);
        $this->rollup($user, '2026-10-10');
        $this->state($user, ['first_useful_record_on' => '2026-09-05']);
    }

    private function metricsOf(User $user): int
    {
        return UsageEvent::query()->where('user_id', $user->id)->count()
            + UsageDailyRollup::query()->where('user_id', $user->id)->count()
            + UsageUserState::query()->where('user_id', $user->id)->count();
    }

    /** O estado de uma base de dados reposta de uma cópia anterior à oposição. */
    private function revertDatabase(User $user): void
    {
        DB::table('users')->where('id', $user->id)->update(['usage_opted_out_at' => null, 'usage_resumed_at' => null]);
        $this->seedMetrics($user);
    }

    /** Exporta o backup pessoal e restaura-o na mesma conta, por um pedido normal. */
    private function restorePersonalBackupInto(User $user): void
    {
        $organization = $user->personalOrganization();
        $this->subscribeOrganizationTo($organization, 'pro');
        app(CurrentOrganization::class)->runFor($organization, function () use ($organization, $user): void {
            $class = SchoolClass::factory()->recycle($organization)->create(['label' => '7.º Z Teste']);
            $class->teachers()->attach($user, ['role' => 'owner']);
        });

        $export = app(CurrentOrganization::class)->runFor($organization, fn () => app(GenerateDataExport::class)->generate($organization, $user));
        $file = new UploadedFile(Storage::disk('local')->path($export->disk_path), 'backup.zip', 'application/zip', null, true);

        $session = ['organization_id' => $organization->id];
        $this->actingAs($user)->withSession($session)->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();
        $import = DataImport::withoutGlobalScope('organization')->where('organization_id', $organization->id)->latest('id')->firstOrFail();
        $this->actingAs($user)->withSession($session)->post("/data-imports/{$import->ulid}/confirm", [])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(DataImportStatus::Imported, $import->fresh()->status);
    }

    /** @return list<array<string, mixed>> */
    private function ledgerLines(): array
    {
        $disk = Storage::disk(OptOutLedger::DISK);

        if (! $disk->exists(OptOutLedger::PATH)) {
            return [];
        }

        return array_map(
            fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            array_values(array_filter(explode("\n", $disk->get(OptOutLedger::PATH)))),
        );
    }

    #[Test]
    public function opting_out_and_resuming_each_write_one_minimal_line_outside_the_database(): void
    {
        app(SetUsageOptOut::class)->optOut($this->teacher);
        // Repetir não muda o estado, por isso não escreve.
        app(SetUsageOptOut::class)->optOut($this->teacher);
        $this->travelTo(Carbon::parse('2026-10-12 11:00:00', 'Europe/Lisbon'));
        app(SetUsageOptOut::class)->optIn($this->teacher);
        app(SetUsageOptOut::class)->optIn($this->teacher);

        $lines = $this->ledgerLines();

        $this->assertCount(2, $lines);
        $this->assertSame(['user_id', 'kind', 'at'], array_keys($lines[0]));
        $this->assertSame($this->teacher->id, $lines[0]['user_id']);
        $this->assertSame('opt_out', $lines[0]['kind']);
        $this->assertSame('2026-10-12T09:00:00Z', $lines[0]['at']);
        $this->assertSame('resume', $lines[1]['kind']);
        $this->assertSame('2026-10-12T10:00:00Z', $lines[1]['at']);

        $raw = Storage::disk(OptOutLedger::DISK)->get(OptOutLedger::PATH);
        $this->assertStringNotContainsString($this->teacher->email, $raw);
        $this->assertStringNotContainsString('Professora', $raw);
    }

    #[Test]
    public function a_failure_writing_the_ledger_never_prevents_the_objection(): void
    {
        // Um ficheiro onde devia estar a pasta: nenhuma escrita é possível.
        Storage::disk(OptOutLedger::DISK)->put('privacy', 'não é uma pasta');
        Log::spy();
        $this->seedMetrics($this->teacher);

        app(SetUsageOptOut::class)->optOut($this->teacher);

        $this->assertNotNull($this->teacher->fresh()->usage_opted_out_at);
        $this->assertSame(0, $this->metricsOf($this->teacher));
        Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => $message === 'usage.opt_out_ledger_failed')->once();
    }

    #[Test]
    public function after_the_database_is_reverted_the_command_reapplies_the_objection_and_erases_the_metrics(): void
    {
        $colleague = $this->person('Colega');
        $this->seedMetrics($colleague);
        $this->seedMetrics($this->teacher);
        app(SetUsageOptOut::class)->optOut($this->teacher);
        $optedOutAt = $this->teacher->fresh()->usage_opted_out_at;

        $this->revertDatabase($this->teacher);
        $this->assertNull($this->teacher->fresh()->usage_opted_out_at);
        $this->assertSame(3, $this->metricsOf($this->teacher));

        $this->artisan('lapis:usage:reconcile-opt-outs')->assertSuccessful();

        $fresh = $this->teacher->fresh();
        $this->assertNotNull($fresh->usage_opted_out_at);
        $this->assertTrue($fresh->usage_opted_out_at->equalTo($optedOutAt), 'O instante original da oposição foi reposto.');
        $this->assertSame(0, $this->metricsOf($this->teacher));
        // As de quem não se opôs ficam intactas.
        $this->assertSame(3, $this->metricsOf($colleague));
        $this->assertNull($colleague->fresh()->usage_opted_out_at);
        // A reaplicação não acrescenta linhas ao registo.
        $this->assertCount(1, $this->ledgerLines());
    }

    #[Test]
    public function running_it_again_changes_nothing(): void
    {
        app(SetUsageOptOut::class)->optOut($this->teacher);
        $this->revertDatabase($this->teacher);

        $this->artisan('lapis:usage:reconcile-opt-outs')->assertSuccessful();
        $first = $this->teacher->fresh()->usage_opted_out_at;
        $auditCount = DB::table('audit_events')->count();
        $this->seedMetrics($this->teacher);

        $this->artisan('lapis:usage:reconcile-opt-outs')->expectsOutputToContain('Oposições reaplicadas: 0')->assertSuccessful();

        $this->assertTrue($this->teacher->fresh()->usage_opted_out_at->equalTo($first));
        $this->assertSame($auditCount, DB::table('audit_events')->count());
        $this->assertCount(1, $this->ledgerLines());
    }

    #[Test]
    public function a_later_resumption_is_respected_and_an_existing_objection_is_never_undone(): void
    {
        $resumer = $this->person('Retomou');
        $keeper = $this->person('Mantem');
        app(SetUsageOptOut::class)->optOut($resumer);
        $this->travelTo(Carbon::parse('2026-10-12 11:00:00', 'Europe/Lisbon'));
        app(SetUsageOptOut::class)->optIn($resumer);
        // A cópia reposta é anterior à oposição de quem retomou.
        $this->revertDatabase($resumer);

        // «Mantem» opôs-se e depois retomou, mas a base (mais antiga) ainda a mostra oposta.
        $this->travelTo(Carbon::parse('2026-10-12 10:00:00', 'Europe/Lisbon'));
        app(SetUsageOptOut::class)->optOut($keeper);
        $this->travelTo(Carbon::parse('2026-10-12 12:00:00', 'Europe/Lisbon'));
        app(SetUsageOptOut::class)->optIn($keeper);
        DB::table('users')->where('id', $keeper->id)->update(['usage_opted_out_at' => '2026-10-12 08:00:00', 'usage_resumed_at' => null]);

        $this->artisan('lapis:usage:reconcile-opt-outs')->assertSuccessful();

        $this->assertNull($resumer->fresh()->usage_opted_out_at, 'Quem retomou depois não volta a ficar oposto.');
        $this->assertSame(3, $this->metricsOf($resumer), 'E as suas métricas não são tocadas.');
        $this->assertNotNull($keeper->fresh()->usage_opted_out_at, 'Uma oposição nunca é desfeita.');
    }

    #[Test]
    public function the_dry_run_says_what_it_would_do_and_writes_nothing(): void
    {
        app(SetUsageOptOut::class)->optOut($this->teacher);
        $this->revertDatabase($this->teacher);
        $auditCount = DB::table('audit_events')->count();

        $this->artisan('lapis:usage:reconcile-opt-outs', ['--dry-run' => true])
            ->expectsOutputToContain('[dry-run] Oposições reaplicadas: 1')
            ->assertSuccessful();

        $this->assertNull($this->teacher->fresh()->usage_opted_out_at);
        $this->assertSame(3, $this->metricsOf($this->teacher));
        $this->assertSame($auditCount, DB::table('audit_events')->count());
        $this->assertCount(1, $this->ledgerLines());
    }

    #[Test]
    public function restoring_a_personal_backup_into_an_account_with_an_objection_does_not_touch_it(): void
    {
        $this->seedMetrics($this->teacher);
        app(SetUsageOptOut::class)->optOut($this->teacher);
        $before = $this->teacher->fresh();

        $this->restorePersonalBackupInto($this->teacher);

        $after = $this->teacher->fresh();
        $this->assertTrue($after->usage_opted_out_at->equalTo($before->usage_opted_out_at));
        $this->assertNull($after->usage_resumed_at);
        $this->assertSame(0, $this->metricsOf($this->teacher), 'O restauro pessoal não volta a registar métricas.');
        $this->assertCount(1, $this->ledgerLines());
    }
}
