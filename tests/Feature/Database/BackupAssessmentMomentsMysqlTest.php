<?php

namespace Tests\Feature\Database;

use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentOrigin;
use App\Models\AuditEvent;
use App\Models\ClassificationScope;
use App\Models\DataImportStatus;
use App\Models\EvaluationSheetExport;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\SheetMomentKind;
use App\Models\User;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Services\Assessment\Moments\AnnulAssessmentMoment;
use App\Services\Assessment\Moments\ConsolidateAssessmentMoment;
use App\Support\Assessment\AssessmentInterval;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Concerns\BuildsAssessmentMomentBackups;
use Tests\Concerns\ConnectsToMysqlServer;
use Tests\Concerns\KeepsScratchSchemaCurrent;
use Tests\Concerns\SubscribesOrganizations;
use Tests\Concerns\WithoutLegacyConversionOnRestore;
use Tests\TestCase;

/**
 * THE BACKUP AND THE RESTORE OF THE CONSOLIDATION MOMENTS, ON A REAL MYSQL (E08, schema v25 to v29).
 *
 * What only a real server decides:
 *
 *  - the JSON column REORDERS the keys of a payload and re-reads its numbers, so a hash computed
 *    before storing has to survive the round trip (`CanonicalPayload`) — for the Pautas, for the
 *    basis of a moment, and for the loose Pauta whose payload carries decimals;
 *  - the CHECKs of `assessment_moments` (content, rectification, status) and its unique
 *    `rectifies_id` accept a restored chain (superseded version and valid version, root first);
 *  - the migration that makes the author nullable is applied, and refuses to go back while a
 *    restored row has none.
 *
 * Nothing is mocked: the world is built with the services, exported, uploaded and confirmed
 * through the routes a teacher uses. The same world and round trip run on SQLite in
 * AssessmentMomentsRoundTripTest.
 *
 * OPT-IN, like BackupRectificationChainMysqlTest and with the same switch (the CI sets it):
 *
 *     RECTIFICATION_MYSQL_SCRATCH=1 DB_HOST=127.0.0.1 DB_PORT=3341 DB_USERNAME=root \
 *         php artisan test --filter=BackupAssessmentMomentsMysqlTest
 *
 * The database `lapis_backup_moments_scratch` is created and migrated once and reused.
 */
class BackupAssessmentMomentsMysqlTest extends TestCase
{
    use BuildsAssessmentMomentBackups;
    use ConnectsToMysqlServer;
    use KeepsScratchSchemaCurrent;
    use SubscribesOrganizations;
    use WithoutLegacyConversionOnRestore;

    private const DATABASE = 'lapis_backup_moments_scratch';

    private const CONNECTION = 'backup_moments_scratch';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutLegacyConversionOnRestore();

        if (env('RECTIFICATION_MYSQL_SCRATCH') !== '1') {
            $this->markTestSkipped('Defina RECTIFICATION_MYSQL_SCRATCH=1 para provar os momentos de consolidação em MySQL.');
        }

        if (! $this->mysqlIsListening()) {
            $this->markTestSkipped('Não há MySQL à escuta em '.$this->host().':'.$this->port().'.');
        }

        $this->useScratchAsTheDefaultConnection();
        $this->ensureSchema();

        Storage::fake('local');
        $this->teacher = User::factory()->create();
    }

    #[Test]
    public function the_checks_the_unique_index_and_the_nullable_author_this_test_depends_on_are_really_there(): void
    {
        $names = $this->scratch()->table('information_schema.CHECK_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', self::DATABASE)->pluck('CONSTRAINT_NAME')->all();

        foreach (['assessment_moments_content_check', 'assessment_moments_rectification_check', 'assessment_moments_superseded_check', 'assessment_moments_status_check'] as $check) {
            $this->assertContains($check, $names);
        }

        $this->assertTrue($this->scratch()->table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', self::DATABASE)->where('INDEX_NAME', 'assessment_moments_rectifies_unique')->where('NON_UNIQUE', 0)->exists());

        foreach (['evaluation_sheet_exports' => 'exported_by', 'assessment_moments' => 'confirmed_by'] as $table => $column) {
            $this->assertSame('YES', $this->scratch()->table('information_schema.COLUMNS')
                ->where('TABLE_SCHEMA', self::DATABASE)->where('TABLE_NAME', $table)->where('COLUMN_NAME', $column)->value('IS_NULLABLE'));
        }
    }

    #[Test]
    public function the_status_and_the_dates_checks_accept_the_three_states_and_refuse_incoherent_rows(): void
    {
        $this->momentWorld($this->teacher);
        $valid = $this->scratch()->table('assessment_moments')->where('status', 'valid')->orderByDesc('id')->first();
        $this->assertNotNull($valid);
        $table = fn () => $this->scratch()->table('assessment_moments')->where('id', $valid->id);

        // Annulled without its date, reason or with a supersession date: refused by the table itself.
        foreach ([
            ['status' => 'annulled'],
            ['status' => 'annulled', 'annulled_at' => '2026-12-17 10:00:00'],
            ['status' => 'annulled', 'annulled_at' => '2026-12-17 10:00:00', 'annulment_reason' => 'Motivo.', 'superseded_at' => '2026-12-17 10:00:00'],
            ['status' => 'valid', 'annulled_at' => '2026-12-17 10:00:00'],
            ['status' => 'superseded', 'superseded_at' => '2026-12-17 10:00:00', 'annulment_reason' => 'Motivo.'],
            ['status' => 'other'],
        ] as $attempt) {
            try {
                $table()->update($attempt);
                $this->fail('O CHECK devia recusar '.json_encode($attempt));
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        $table()->update(['status' => 'annulled', 'annulled_at' => '2026-12-17 10:00:00', 'annulment_reason' => 'Motivo.']);
        $this->assertSame('annulled', $table()->value('status'));
        $table()->update(['status' => 'valid', 'annulled_at' => null, 'annulment_reason' => null]);
        $this->assertSame('valid', $table()->value('status'));
    }

    #[Test]
    public function an_annulled_chain_round_trips_and_the_migration_will_not_go_back_over_it(): void
    {
        $this->momentWorld($this->teacher);
        $organization = $this->teacher->personalOrganization();
        $this->inTenant($organization, function (): void {
            $valid = AssessmentMoment::query()->where('status', 'valid')->orderByDesc('id')->firstOrFail();
            app(AnnulAssessmentMoment::class)->annul($valid, $this->teacher, 'Guardado por engano, não vale.');
        });
        $origin = $this->momentsOf($organization);
        $this->assertSame(['superseded', 'annulled'], array_column($origin['moments'], 'status'));

        $other = User::factory()->create();
        $destination = $other->personalOrganization();
        $this->confirmImport($this->uploadInto($this->exportBackup($this->teacher, $organization), $other, $destination), $other, $destination);

        $restored = $this->momentsOf($destination);
        $this->assertSame($origin['moments'], $restored['moments']);
        $this->assertTrue($restored['intact']);
        $this->assertSame(0, (int) $this->scratch()->table('assessment_moments')->where('organization_id', $destination->id)->where('status', 'valid')->count());
        $this->assertSame(1, (int) $this->scratch()->table('assessment_moments')->where('organization_id', $destination->id)->where('status', 'annulled')->count());

        $migration = require base_path('database/migrations/2026_12_05_000100_allow_annulling_an_assessment_moment.php');

        try {
            $migration->down();
            $this->fail('A migração devia recusar-se a reverter.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('anulados', $exception->getMessage());
        }

        $this->assertTrue($this->scratch()->getSchemaBuilder()->hasColumn('assessment_moments', 'annulled_at'));
    }

    #[Test]
    public function the_synthesis_check_is_there_and_refuses_one_sided_rows(): void
    {
        $names = $this->scratch()->table('information_schema.CHECK_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', self::DATABASE)->pluck('CONSTRAINT_NAME')->all();
        $this->assertContains('assessment_moments_synthesis_check', $names);

        $this->momentWorld($this->teacher);
        $row = $this->scratch()->table('assessment_moments')->orderByDesc('id')->first();
        $table = fn () => $this->scratch()->table('assessment_moments')->where('id', $row->id);

        foreach ([['synthesis' => '{"version":1}'], ['synthesis_hash' => str_repeat('a', 64)]] as $attempt) {
            try {
                $table()->update($attempt);
                $this->fail('O CHECK devia recusar '.json_encode($attempt));
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        $table()->update(['synthesis' => '{"version":1}', 'synthesis_hash' => str_repeat('a', 64)]);
        $table()->update(['synthesis' => null, 'synthesis_hash' => null]);
        $this->assertNull($table()->value('synthesis'));
    }

    #[Test]
    public function a_year_final_with_its_synthesis_round_trips_and_the_hash_holds_after_the_json_column(): void
    {
        $this->momentWorld($this->teacher);
        $organization = $this->teacher->personalOrganization();

        $this->inTenant($organization, function (): void {
            $class = SchoolClass::query()->firstOrFail();
            $period = $class->academicYear->periods()->orderByDesc('sequence')->firstOrFail();

            app(ConsolidateAssessmentMoment::class)->captureAndConsolidate(
                $class, $period, ClassificationScope::Period,
                app(CaptureEvaluationSheet::class)->yearFinalTitle($class->academicYear), Carbon::parse('2025-12-16'),
                $this->teacher, SheetMomentKind::Final, AssessmentMomentOrigin::EvaluationSheet,
            );
        });

        $origin = $this->momentsOf($organization);
        $year = collect($origin['moments'])->firstWhere('kind', 'year_final');
        $this->assertNotNull($year['synthesis_hash'], 'o final do ano devia ter a avaliação contínua');
        $this->assertTrue($year['synthesis_intact'], 'o hash devia aguentar a coluna JSON do MySQL');
        $this->assertNull(collect($origin['moments'])->firstWhere('kind', '!=', 'year_final')['synthesis_hash']);

        $other = User::factory()->create();
        $destination = $other->personalOrganization();
        $this->confirmImport($this->uploadInto($this->exportBackup($this->teacher, $organization), $other, $destination), $other, $destination);

        $restored = $this->momentsOf($destination);
        $this->assertSame($origin['moments'], $restored['moments']);

        $migration = require base_path('database/migrations/2026_12_06_000100_add_year_synthesis_to_assessment_moments.php');

        try {
            $migration->down();
            $this->fail('A migração devia recusar-se a reverter.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('avaliação contínua', $exception->getMessage());
        }

        $this->assertTrue($this->scratch()->getSchemaBuilder()->hasColumn('assessment_moments', 'synthesis'));
    }

    #[Test]
    public function the_interval_check_is_there_and_refuses_one_sided_or_inverted_rows(): void
    {
        $names = $this->scratch()->table('information_schema.CHECK_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', self::DATABASE)->pluck('CONSTRAINT_NAME')->all();
        $this->assertContains('evaluation_sheet_exports_interval_check', $names);

        $this->momentWorld($this->teacher);
        $row = $this->scratch()->table('evaluation_sheet_exports')->orderByDesc('id')->first();
        $table = fn () => $this->scratch()->table('evaluation_sheet_exports')->where('id', $row->id);

        foreach ([
            ['interval_starts_on' => '2025-11-01'],
            ['interval_ends_on' => '2025-11-30'],
            ['interval_starts_on' => '2025-11-30', 'interval_ends_on' => '2025-11-01'],
        ] as $attempt) {
            try {
                $table()->update($attempt);
                $this->fail('O CHECK devia recusar '.json_encode($attempt));
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        $table()->update(['interval_starts_on' => '2025-11-01', 'interval_ends_on' => '2025-11-30']);
        $table()->update(['interval_starts_on' => '2025-11-30', 'interval_ends_on' => '2025-11-30']);
        $table()->update(['interval_starts_on' => null, 'interval_ends_on' => null]);
        $this->assertNull($table()->value('interval_starts_on'));
    }

    #[Test]
    public function a_custom_interval_moment_round_trips_and_the_migration_will_not_go_back_over_it(): void
    {
        $this->momentWorld($this->teacher);
        $organization = $this->teacher->personalOrganization();

        $this->inTenant($organization, function (): void {
            $class = SchoolClass::query()->firstOrFail();
            $period = $class->academicYear->periods()->orderBy('sequence')->firstOrFail();

            app(ConsolidateAssessmentMoment::class)->captureAndConsolidate(
                $class, $period, ClassificationScope::Period, 'Revisão do início do ano', Carbon::parse('2025-12-15'),
                $this->teacher, SheetMomentKind::Final, AssessmentMomentOrigin::EvaluationSheet,
                interval: new AssessmentInterval($period->starts_on->toDateString(), '2025-12-10'),
            );
        });

        $intervalRows = fn (Organization $org): array => $this->inTenant($org, fn (): array => EvaluationSheetExport::query()
            ->whereNotNull('interval_starts_on')->orderBy('scope')->get()
            ->map(fn (EvaluationSheetExport $sheet): array => [
                'scope' => $sheet->scope->value, 'from' => $sheet->interval_starts_on?->toDateString(), 'to' => $sheet->interval_ends_on?->toDateString(),
                'hash' => $sheet->payload_hash, 'intact' => $sheet->isIntact(), 'payload_interval' => $sheet->payload['interval']['ends_on'] ?? null,
            ])->all());

        $origin = $this->momentsOf($organization);
        $this->assertTrue($origin['intact'], 'o hash devia aguentar a coluna JSON do MySQL');
        $this->assertCount(2, $intervalRows($organization));
        $custom = collect($origin['moments'])->firstWhere('label', 'Revisão do início do ano');
        $this->assertSame('custom', $custom['kind']);
        $this->assertSame('2025-12-10', $custom['reference_date']);

        $other = User::factory()->create();
        $destination = $other->personalOrganization();
        $this->confirmImport($this->uploadInto($this->exportBackup($this->teacher, $organization), $other, $destination), $other, $destination);

        $this->assertSame($intervalRows($organization), $intervalRows($destination));
        $this->assertSame($origin['moments'], $this->momentsOf($destination)['moments']);

        $migration = require base_path('database/migrations/2026_12_07_000100_add_custom_interval_to_evaluation_sheet_exports.php');

        try {
            $migration->down();
            $this->fail('A migração devia recusar-se a reverter.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('intervalo de datas', $exception->getMessage());
        }

        $this->assertTrue($this->scratch()->getSchemaBuilder()->hasColumn('evaluation_sheet_exports', 'interval_starts_on'));
    }

    #[Test]
    public function the_content_check_accepts_a_converted_moment_with_one_pauta_or_an_interim_and_nothing_else(): void
    {
        $this->momentWorld($this->teacher);
        $template = (array) $this->scratch()->table('assessment_moments')->orderBy('id')->first();
        $sheets = $this->scratch()->table('evaluation_sheet_exports')->orderBy('id')->pluck('id')->all();
        $next = 0;

        $insert = function (array $changes) use ($template, &$next): void {
            $next++;
            $this->scratch()->table('assessment_moments')->insert([
                ...array_diff_key($template, ['id' => 1]),
                'ulid' => (string) Str::ulid(),
                'rectifies_id' => null, 'root_id' => null, 'rectification_reason' => null, 'version' => 1,
                'status' => 'valid', 'superseded_at' => null, 'annulled_at' => null, 'annulled_by' => null, 'annulment_reason' => null,
                'synthesis' => null, 'synthesis_hash' => null,
                'period_sheet_id' => null, 'accumulated_sheet_id' => null, 'interim_assessment_id' => null,
                ...$changes,
            ]);
        };

        // Accepted: a converted moment with ONE Pauta, in either column.
        $insert(['origin' => 'legacy_conversion', 'period_sheet_id' => $sheets[0]]);
        $insert(['origin' => 'legacy_conversion', 'accumulated_sheet_id' => $sheets[1]]);

        $refused = [
            'two pautas with the converted origin' => ['origin' => 'legacy_conversion', 'period_sheet_id' => $sheets[2], 'accumulated_sheet_id' => $sheets[3]],
            'no content with the converted origin' => ['origin' => 'legacy_conversion'],
            'one pauta with another origin' => ['origin' => 'evaluation_sheet', 'period_sheet_id' => $sheets[2]],
            'an unknown origin' => ['origin' => 'invented', 'period_sheet_id' => $sheets[2], 'accumulated_sheet_id' => $sheets[3]],
        ];

        foreach ($refused as $why => $changes) {
            try {
                $insert($changes);
                $this->fail("O CHECK devia recusar: {$why}.");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        // The other origins still need the two Pautas (or the interim assessment).
        $insert(['origin' => 'evaluation_sheet', 'period_sheet_id' => $sheets[2], 'accumulated_sheet_id' => $sheets[3]]);
    }

    #[Test]
    public function the_migration_that_adds_the_converted_origin_refuses_to_go_back_while_one_exists(): void
    {
        $this->momentWorld($this->teacher);
        $template = (array) $this->scratch()->table('assessment_moments')->orderBy('id')->first();
        $sheet = $this->scratch()->table('evaluation_sheet_exports')->orderBy('id')->value('id');

        $this->scratch()->table('assessment_moments')->insert([
            ...array_diff_key($template, ['id' => 1]),
            'ulid' => (string) Str::ulid(),
            'origin' => 'legacy_conversion', 'period_sheet_id' => $sheet, 'accumulated_sheet_id' => null, 'interim_assessment_id' => null,
            'rectifies_id' => null, 'root_id' => null, 'rectification_reason' => null, 'version' => 1,
            'status' => 'valid', 'superseded_at' => null, 'annulled_at' => null, 'annulled_by' => null, 'annulment_reason' => null,
            'synthesis' => null, 'synthesis_hash' => null,
        ]);

        $migration = require base_path('database/migrations/2026_12_08_000100_allow_legacy_conversion_moment_origin.php');

        try {
            $migration->down();
            $this->fail('A migração devia recusar-se a reverter.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('convertidos', $exception->getMessage());
        }

        $clause = (string) $this->scratch()->table('information_schema.CHECK_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', self::DATABASE)->where('CONSTRAINT_NAME', 'assessment_moments_origin_check')->value('CHECK_CLAUSE');
        $this->assertStringContainsString('legacy_conversion', $clause);
    }

    #[Test]
    public function the_hashes_hold_after_the_json_column_has_reordered_and_reread_them(): void
    {
        $this->momentWorld($this->teacher);
        $origin = $this->momentsOf($this->teacher->personalOrganization());

        // Reread from the real column: payloads (with their decimals) and bases.
        $this->assertTrue($origin['intact']);
        $this->assertCount(5, $origin['sheets']);
        $this->assertSame(['superseded', 'valid'], array_column($origin['moments'], 'status'));

        $stored = $this->scratch()->table('evaluation_sheet_exports')->where('moment_label', 'Pauta antiga')->value('payload');
        $this->assertStringContainsString('1.23456789012345', (string) $stored);
    }

    #[Test]
    public function a_chain_with_a_superseded_and_a_valid_version_round_trips_into_another_account(): void
    {
        $this->momentWorld($this->teacher);
        $origin = $this->momentsOf($this->teacher->personalOrganization());
        $file = $this->exportBackup($this->teacher, $this->teacher->personalOrganization());

        $other = User::factory()->create();
        $destination = $other->personalOrganization();
        $import = $this->uploadInto($file, $other, $destination);
        $this->confirmImport($import, $other, $destination);

        $restored = $this->momentsOf($destination);

        $this->assertSame(DataImportStatus::Imported, $import->fresh()->status);
        $this->assertSame($origin['moments'], $restored['moments']);
        $this->assertSame($origin['sheets'], $restored['sheets']);
        $this->assertTrue($restored['intact'], 'a restored payload no longer matches its hash');
        $this->assertSame([null], $restored['authors']);
        $this->assertSame(1, (int) $this->scratch()->table('assessment_moments')->where('organization_id', $destination->id)->where('status', 'valid')->count());
        $this->assertSame(2, $import->fresh()->summary['assessment_moments_created']);

        $event = AuditEvent::withoutGlobalScopes()->where('event', 'data_import.completed')->latest('id')->firstOrFail();
        $this->assertSame(2, $event->properties['assessment_moments_created']);
        $this->assertSame(0, AuditEvent::withoutGlobalScopes()->where('organization_id', $destination->id)->where('event', 'like', 'assessment_moment.%')->count());

        // And again: nothing is added.
        $again = $this->uploadInto($file, $other, $destination);
        $this->confirmImport($again, $other, $destination);
        $this->assertSame($restored, $this->momentsOf($destination));
    }

    #[Test]
    public function the_migration_will_not_go_back_while_a_restored_row_has_no_author(): void
    {
        $this->momentWorld($this->teacher);
        $other = User::factory()->create();
        $destination = $other->personalOrganization();
        $this->confirmImport($this->uploadInto($this->exportBackup($this->teacher, $this->teacher->personalOrganization()), $other, $destination), $other, $destination);

        $migration = require base_path('database/migrations/2026_12_04_000100_let_a_restored_sheet_or_moment_keep_an_unresolved_author.php');

        try {
            $migration->down();
            $this->fail('A migração devia recusar-se a reverter.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('autoria', $exception->getMessage());
        }

        $this->assertSame('YES', $this->scratch()->table('information_schema.COLUMNS')
            ->where('TABLE_SCHEMA', self::DATABASE)->where('TABLE_NAME', 'assessment_moments')->where('COLUMN_NAME', 'confirmed_by')->value('IS_NULLABLE'));
        $this->assertGreaterThan(0, EvaluationSheetExport::withoutGlobalScopes()->whereNull('exported_by')->count());
    }

    // -------------------------------------------------------------- helpers

    private function scratch(): Connection
    {
        return DB::connection(self::CONNECTION);
    }

    private function useScratchAsTheDefaultConnection(): void
    {
        $this->serverPdo()->exec('CREATE DATABASE IF NOT EXISTS `'.self::DATABASE.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

        Config::set('database.connections.'.self::CONNECTION, [
            'driver' => 'mysql',
            'host' => $this->host(),
            'port' => $this->port(),
            'database' => self::DATABASE,
            'username' => (string) env('DB_USERNAME', 'root'),
            'password' => (string) env('DB_PASSWORD', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
            'engine' => null,
        ]);
        // The application's own models and services use the DEFAULT connection:
        // pointing it here is what makes this the real restore on the real schema.
        Config::set('database.default', self::CONNECTION);

        DB::purge(self::CONNECTION);
    }

    /** Migrated once and reused; a run that died halfway starts the schema again. */
    private function ensureSchema(): void
    {
        $schema = $this->scratch()->getSchemaBuilder();

        // Um esquema de outro ramo (sem a migração mais recente deste) refaz-se, mesmo que as tabelas existam.
        $ready = $this->scratchSchemaIsCurrent($this->scratch())
            && $schema->hasTable('assessment_moments')
            && $schema->hasColumn('assessment_moments', 'confirmed_by')
            && $schema->hasColumn('assessment_moments', 'annulled_at')
            && $schema->hasColumn('assessment_moments', 'synthesis')
            && $schema->hasColumn('evaluation_sheet_exports', 'interval_starts_on')
            && str_contains((string) $this->scratch()->table('information_schema.CHECK_CONSTRAINTS')
                ->where('CONSTRAINT_SCHEMA', self::DATABASE)->where('CONSTRAINT_NAME', 'assessment_moments_origin_check')->value('CHECK_CLAUSE'), 'legacy_conversion')
            && $this->scratch()->table('scales')->exists()
            && $this->scratch()->table('information_schema.COLUMNS')
                ->where('TABLE_SCHEMA', self::DATABASE)->where('TABLE_NAME', 'assessment_moments')->where('COLUMN_NAME', 'confirmed_by')
                ->value('IS_NULLABLE') === 'YES';

        if ($ready) {
            return;
        }

        $this->assertSame(0, Artisan::call('migrate:fresh', ['--database' => self::CONNECTION, '--force' => true]), Artisan::output());
        $this->seed(ReferenceDataSeeder::class);
    }
}
