<?php

namespace Tests\Feature\DataImports;

use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentStatus;
use App\Models\AuditEvent;
use App\Models\DataImport;
use App\Models\EvaluationSheetExport;
use App\Models\Organization;
use App\Models\Report;
use App\Models\ReportScopeKind;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\User;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Services\Import\Backup\BuildImportPlan;
use App\Support\Hashing\CanonicalPayload;
use App\Support\Import\Backup\BackupSchemaCompatibility;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\BuildsRectificationChainBackups;
use Tests\Concerns\SubscribesOrganizations;
use Tests\Concerns\WithoutLegacyConversionOnRestore;
use Tests\TestCase;
use ZipArchive;

/**
 * Schema v25 (E08, terceira etapa) — os momentos de consolidação e as Pautas guardadas
 * na exportação e no restauro.
 *
 * A fonte tem uma cadeia de dois momentos (a primeira versão retificada), uma Pauta
 * solta anterior aos momentos e a pauta companheira de cada leitura. O relógio fixa-se
 * ANTES de qualquer dado.
 */
class AssessmentMomentsPortabilityTest extends TestCase
{
    use BuildsRectificationChainBackups;
    use RefreshDatabase;
    use SubscribesOrganizations;
    use WithoutLegacyConversionOnRestore;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutLegacyConversionOnRestore();

        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
        $this->other = User::factory()->create(['email' => 'rui.pinto@lapis.test']);
    }

    private function org(User $user): Organization
    {
        return $user->personalOrganization();
    }

    private function sourceClass(): SchoolClass
    {
        return $this->inTenant($this->org($this->teacher), fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail());
    }

    /** Guarda a pauta do 1.º semestre (cria o momento v1), altera uma nota e retifica (v2). */
    private function sourceWorld(bool $rectify = true): void
    {
        $class = $this->sourceClass();
        $period = $this->inTenant($this->org($this->teacher), fn () => $class->academicYear->periods()->where('sequence', 1)->firstOrFail());

        $this->actingAs($this->teacher)->post("/classes/{$class->ulid}/pauta-avaliacao/{$period->ulid}/guardar", [
            'moment_label' => 'Final do 1.º Semestre', 'effective_at' => '2026-12-10',
        ])->assertRedirect();

        // Uma Pauta solta, anterior aos momentos.
        $this->inTenant($this->org($this->teacher), function () use ($class, $period): void {
            $latest = EvaluationSheetExport::query()->latest('id')->firstOrFail();
            $payload = $latest->payload;
            $payload['moment']['label'] = 'Pauta antiga';
            EvaluationSheetExport::create([
                'class_id' => $class->id, 'academic_period_id' => $period->id, 'scope' => $latest->scope,
                'adapter' => 'snapshot', 'moment_label' => 'Pauta antiga', 'effective_at' => '2026-12-01',
                'payload' => $payload, 'payload_hash' => CanonicalPayload::hash($payload), 'warning_count' => 0,
                'exported_with_warnings' => false, 'file_disk' => 'local', 'exported_by' => $this->teacher->id,
                'exported_at' => Carbon::parse('2026-12-01 09:00:00'),
            ]);
        });

        if ($rectify) {
            $this->rectifyLatest();
        }
    }

    private function rectifyLatest(): void
    {
        $this->travelTo(Carbon::parse('2026-12-16 10:00:00'));
        $class = $this->sourceClass();
        $moment = $this->inTenant($this->org($this->teacher), function (): AssessmentMoment {
            StudentItemScore::query()->where('result_state', 'assessed')->orderBy('id')->firstOrFail()->update(['points_earned' => 1]);

            return AssessmentMoment::query()->where('status', 'valid')->orderByDesc('id')->firstOrFail();
        });

        $this->actingAs($this->teacher)->post("/classes/{$class->ulid}/momentos/{$moment->ulid}/retificar", [
            'reason' => 'Corrigi uma nota lançada por engano.',
        ])->assertRedirect();
    }

    /** @return array<string, mixed> */
    private function sourceJson(): array
    {
        return $this->backupJson($this->exportBackup($this->teacher, $this->org($this->teacher)));
    }

    private function restore(UploadedFile $file, User $actor): DataImport
    {
        $import = $this->uploadInto($file, $actor, $this->org($actor));
        $this->confirmImport($import, $actor, $this->org($actor));

        return $import->refresh();
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function fileOf(array $json): UploadedFile
    {
        return $this->rewriteBackup($this->exportBackup($this->teacher, $this->org($this->teacher)), fn (array $old): array => $json);
    }

    /** @return array<string, mixed> */
    private function history(User $user, string $classLabel = '7.º A'): array
    {
        $class = $this->inTenant($this->org($user), fn (): SchoolClass => SchoolClass::where('label', $classLabel)->firstOrFail());

        $response = $this->actingAs($user)->withSession(['organization_id' => $this->org($user)->id])
            ->get("/classes/{$class->ulid}/pauta-avaliacao/historico");
        $response->assertOk();

        /** @var array<string, mixed> $page */
        $page = $response->viewData('page');

        return $this->withoutIdentity(['moments' => $page['props']['moments'], 'entries' => $page['props']['entries']]);
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private function withoutIdentity(array $value): array
    {
        $out = [];

        foreach ($value as $key => $item) {
            if (in_array($key, ['ulid', 'key', 'sheet_ulid', 'interim_ulid', 'confirmed_by', 'original_author', 'rectified_by', 'annulled_by', 'author'], true)) {
                continue;
            }

            $out[$key] = is_array($item) ? $this->withoutIdentity($item) : $item;
        }

        return $out;
    }

    /**
     * The blocks of Pauta payloads of a backup zip: entry name => (ulid => payload).
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function blocksOf(UploadedFile $file): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file->getPathname()));
        $blocks = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);

            if (str_starts_with($name, 'pautas-guardadas/')) {
                $raw = (string) $zip->getFromIndex($i);
                $this->assertStringNotContainsString("\n", $raw, 'a block is compact JSON');
                $blocks[$name] = json_decode($raw, true);
            }
        }

        $zip->close();

        return $blocks;
    }

    /**
     * A copy of the zip with entries changed: name => bytes, or null to remove it.
     *
     * @param  array<string, string|null>  $changes
     */
    private function withEntries(UploadedFile $file, array $changes): UploadedFile
    {
        $copy = tempnam(sys_get_temp_dir(), 'lapis-moments-').'.zip';
        copy($file->getPathname(), $copy);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));

        foreach ($changes as $name => $bytes) {
            $bytes === null ? $zip->deleteName($name) : $zip->addFromString($name, $bytes);
        }

        $zip->close();

        return new UploadedFile($copy, 'backup.zip', 'application/zip', null, true);
    }

    /** @return array<string, int> */
    private function counts(User $user): array
    {
        return $this->inTenant($this->org($user), fn (): array => [
            'moments' => AssessmentMoment::query()->count(),
            'valid' => AssessmentMoment::query()->where('status', 'valid')->count(),
            'sheets' => EvaluationSheetExport::query()->count(),
        ]);
    }

    // ------------------------------------------------------------- the file

    #[Test]
    public function the_backup_carries_the_pautas_and_the_chain_of_moments(): void
    {
        $this->sourceWorld();
        $file = $this->exportBackup($this->teacher, $this->org($this->teacher));
        $json = $this->backupJson($file);

        $this->assertSame(57, BackupSchemaCompatibility::CURRENT);
        $this->assertSame(57, $json['schema_version']);
        $this->assertContains('assessment_moments', $json['capabilities']);

        // v1 (2 pautas) + v2 (2 pautas) + a solta.
        $this->assertCount(5, $json['evaluation_sheet_exports']);
        $this->assertCount(2, $json['assessment_moments']);

        [$first, $second] = $json['assessment_moments'];
        $this->assertSame('superseded', $first['status']);
        $this->assertNotNull($first['superseded_at']);
        $this->assertSame('valid', $second['status']);
        $this->assertSame($first['ulid'], $second['rectifies_ulid']);
        $this->assertSame($first['ulid'], $second['root_ulid']);
        $this->assertSame(2, $second['version']);
        $this->assertSame('Corrigi uma nota lançada por engano.', $second['rectification_reason']);
        $this->assertSame($this->teacher->email, $second['confirmed_by_email']);
        $this->assertSame(CanonicalPayload::hash($second['basis']), $second['basis_hash']);
        $this->assertNotNull($second['assessment_profile_version_ulid']);

        $sheetUlids = array_column($json['evaluation_sheet_exports'], 'ulid');
        $this->assertContains($second['period_sheet_ulid'], $sheetUlids);
        $this->assertContains($second['accumulated_sheet_ulid'], $sheetUlids);

        // The payloads are not in the main file: each Pauta names the block that holds it.
        $blocks = $this->blocksOf($file);

        foreach ($json['evaluation_sheet_exports'] as $sheet) {
            $this->assertArrayNotHasKey('file_path', $sheet);
            $this->assertArrayNotHasKey('payload', $sheet);
            $this->assertMatchesRegularExpression('#^pautas-guardadas/\d{3}\.json$#', $sheet['payload_block']);
            $this->assertSame(CanonicalPayload::hash($blocks[$sheet['payload_block']][$sheet['ulid']]), $sheet['payload_hash']);
        }

        $this->assertFalse($json['evaluation_sheets_omitted']);
        $this->assertNull($json['evaluation_sheets_omitted_reason']);
    }

    // ------------------------------------------------------------- the restore

    #[Test]
    public function a_restore_into_another_account_leaves_the_same_history_without_recalculating(): void
    {
        $this->sourceWorld();
        $before = $this->history($this->teacher);
        $json = $this->sourceJson();
        $sourceCounts = $this->counts($this->teacher);

        $import = $this->restore($this->fileOf($json), $this->other);

        $this->assertSame(5, $import->summary['evaluation_sheet_exports_created']);
        $this->assertSame(2, $import->summary['assessment_moments_created']);
        $this->assertSame($before, $this->history($this->other));
        $this->assertSame($sourceCounts, $this->counts($this->other));
        // The source account is untouched.
        $this->assertSame($sourceCounts, $this->counts($this->teacher));

        $this->inTenant($this->org($this->other), function () use ($json): void {
            $moments = AssessmentMoment::query()->orderBy('version')->get();

            // Same payloads and hashes as exported: nothing is rebuilt.
            $this->assertEqualsCanonicalizing(
                array_column($json['evaluation_sheet_exports'], 'payload_hash'),
                EvaluationSheetExport::query()->pluck('payload_hash')->all(),
            );

            foreach (EvaluationSheetExport::query()->get() as $sheet) {
                $this->assertTrue($sheet->isIntact());
                $this->assertNull($sheet->file_path);
                $this->assertNull($sheet->exported_by);
            }

            $this->assertSame(['superseded', 'valid'], $moments->map(fn (AssessmentMoment $m): string => $m->status->value)->all());
            $this->assertSame($moments[0]->id, $moments[1]->rectifies_id);
            $this->assertSame($moments[0]->id, $moments[1]->root_id);
            $this->assertSame('Corrigi uma nota lançada por engano.', $moments[1]->rectification_reason);
            $this->assertEqualsCanonicalizing(array_column($json['assessment_moments'], 'basis_hash'), $moments->pluck('basis_hash')->all());

            foreach ($moments as $moment) {
                $this->assertNull($moment->confirmed_by);
                $this->assertSame(CanonicalPayload::hash($moment->basis), $moment->basis_hash);
            }

            // A restore consolidates and rectifies nothing: one aggregate event, none per moment.
            $this->assertSame(0, AuditEvent::query()->where('event', 'like', 'assessment_moment.%')->count());
        });

        $events = AuditEvent::withoutGlobalScopes()->where('organization_id', $this->org($this->other)->id)->where('event', 'data_import.completed')->get();
        $this->assertCount(1, $events);
        $this->assertSame(2, $events[0]->properties['assessment_moments_created']);
    }

    #[Test]
    public function the_restored_moment_says_the_original_author_is_unknown_and_never_the_importer(): void
    {
        $this->sourceWorld();
        $this->restore($this->fileOf($this->sourceJson()), $this->other);

        $class = $this->inTenant($this->org($this->other), fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail());
        $response = $this->actingAs($this->other)->withSession(['organization_id' => $this->org($this->other)->id])
            ->get("/classes/{$class->ulid}/pauta-avaliacao/historico");
        $page = $response->viewData('page');

        foreach ($page['props']['moments'][0]['versions'] as $version) {
            $this->assertNull($version['confirmed_by']);
        }
    }

    #[Test]
    public function the_author_is_kept_only_when_the_email_is_the_importing_accounts(): void
    {
        $this->sourceWorld();
        $json = $this->sourceJson();

        foreach ($json['assessment_moments'] as $i => $row) {
            $json['assessment_moments'][$i]['confirmed_by_email'] = strtoupper($this->other->email);
        }

        $this->restore($this->fileOf($json), $this->other);

        $this->inTenant($this->org($this->other), function (): void {
            $this->assertSame([$this->other->id], AssessmentMoment::query()->pluck('confirmed_by')->unique()->values()->all());
        });
    }

    #[Test]
    public function restoring_twice_does_not_duplicate_anything(): void
    {
        $this->sourceWorld();
        $json = $this->sourceJson();

        $this->restore($this->fileOf($json), $this->other);
        $first = $this->counts($this->other);
        $second = $this->restore($this->fileOf($json), $this->other);

        $this->assertSame($first, $this->counts($this->other));
        $this->assertSame(0, $second->summary['assessment_moments_created'] ?? 0);
        $this->assertSame(0, $second->summary['evaluation_sheet_exports_created'] ?? 0);
    }

    #[Test]
    public function restoring_into_the_source_account_changes_nothing(): void
    {
        $this->sourceWorld();
        $json = $this->sourceJson();
        $before = $this->counts($this->teacher);
        $ids = $this->inTenant($this->org($this->teacher), fn (): array => AssessmentMoment::query()->orderBy('id')->pluck('status', 'id')->all());

        $this->uploadInto($this->fileOf($json), $this->teacher, $this->org($this->teacher));

        $this->assertSame($before, $this->counts($this->teacher));
        $this->assertSame($ids, $this->inTenant($this->org($this->teacher), fn (): array => AssessmentMoment::query()->orderBy('id')->pluck('status', 'id')->all()));
    }

    #[Test]
    public function a_file_up_to_v24_imports_as_before_with_no_moments(): void
    {
        $this->sourceWorld();
        $json = $this->sourceJson();
        $json['schema_version'] = 24;
        unset($json['evaluation_sheet_exports'], $json['assessment_moments']);

        $import = $this->restore($this->fileOf($json), $this->other);

        $this->assertSame(24, $import->source_schema_version);
        $this->assertSame(0, $this->counts($this->other)['moments']);
        $this->assertSame(0, $this->counts($this->other)['sheets']);
        $this->assertGreaterThan(0, SchoolClass::withoutGlobalScope('organization')->where('label', '7.º A')->count());
    }

    #[Test]
    public function a_moment_whose_pauta_is_missing_is_not_written_and_leaves_no_loose_companion(): void
    {
        $this->sourceWorld(rectify: false);
        $json = $this->sourceJson();
        $moment = $json['assessment_moments'][0];
        $json['evaluation_sheet_exports'] = array_values(array_filter(
            $json['evaluation_sheet_exports'],
            fn (array $sheet): bool => $sheet['ulid'] !== $moment['accumulated_sheet_ulid'],
        ));

        $this->restore($this->fileOf($json), $this->other);

        $counts = $this->counts($this->other);
        $this->assertSame(0, $counts['moments']);
        // Only the loose Pauta; the period reading of the moment did not come alone.
        $this->assertSame(1, $counts['sheets']);
    }

    #[Test]
    public function a_basis_or_payload_that_no_longer_matches_its_hash_is_refused(): void
    {
        $this->sourceWorld(rectify: false);
        $json = $this->sourceJson();
        $json['assessment_moments'][0]['basis']['engine_version'] = 'adulterada';

        $this->restore($this->fileOf($json), $this->other);
        $this->assertSame(0, $this->counts($this->other)['moments']);
        // The Pautas of a moment the file carries but that was refused never restore without it:
        // only the loose one (no moment points at it) comes.
        $this->assertSame(1, $this->counts($this->other)['sheets']);

        // A payload altered INSIDE its block no longer matches its hash: the Pauta is refused, and
        // with it the moment that needs it.
        $file = $this->exportBackup($this->teacher, $this->org($this->teacher));
        $blocks = $this->blocksOf($file);
        $name = array_key_first($blocks);
        $ulid = $this->backupJson($file)['assessment_moments'][0]['period_sheet_ulid'];
        $blocks[$name][$ulid]['warnings'][] = 'adulterado';
        $tampered = $this->withEntries($file, [$name => (string) json_encode($blocks[$name])]);
        $third = User::factory()->create();
        $this->restore($tampered, $third);
        $this->assertSame(0, $this->counts($third)['moments']);
        $this->assertSame(1, $this->counts($third)['sheets']);
    }

    #[Test]
    public function a_chain_with_two_valid_versions_is_refused_whole(): void
    {
        $this->sourceWorld();
        $json = $this->sourceJson();
        $json['assessment_moments'][0]['status'] = 'valid';
        $json['assessment_moments'][0]['superseded_at'] = null;

        $this->restore($this->fileOf($json), $this->other);

        $this->assertSame(0, $this->counts($this->other)['moments']);
    }

    #[Test]
    public function an_unresolvable_profile_version_is_left_empty_and_the_moment_still_restores(): void
    {
        $this->sourceWorld(rectify: false);
        $json = $this->sourceJson();
        $json['assessment_moments'][0]['assessment_profile_version_ulid'] = (string) Str::ulid();

        $this->restore($this->fileOf($json), $this->other);

        $this->inTenant($this->org($this->other), function (): void {
            $moment = AssessmentMoment::query()->firstOrFail();
            $this->assertNull($moment->assessment_profile_version_id);
            $this->assertSame(CanonicalPayload::hash($moment->basis), $moment->basis_hash);
        });
    }

    // ------------------------------------------------------------- chains and states

    #[Test]
    public function an_account_that_rectified_after_the_export_keeps_its_own_valid_version(): void
    {
        $this->sourceWorld(rectify: false);
        $olderFile = $this->fileOf($this->sourceJson());
        $this->rectifyLatest();
        $valid = $this->inTenant($this->org($this->teacher), fn (): array => AssessmentMoment::query()->orderBy('id')->pluck('status', 'ulid')->all());

        $this->uploadInto($olderFile, $this->teacher, $this->org($this->teacher));

        $this->assertSame($valid, $this->inTenant($this->org($this->teacher), fn (): array => AssessmentMoment::query()->orderBy('id')->pluck('status', 'ulid')->all()));
        $this->assertSame(1, $this->counts($this->teacher)['valid']);
    }

    #[Test]
    public function a_chain_the_account_has_in_part_is_never_completed_so_it_never_has_two_valid_versions(): void
    {
        $this->sourceWorld(rectify: false);
        $v1File = $this->fileOf($this->sourceJson());
        $this->rectifyLatest();
        $fullFile = $this->fileOf($this->sourceJson());

        $this->restore($v1File, $this->other);
        $this->assertSame(1, $this->counts($this->other)['moments']);

        // The file has v1 (superseded) and v2 (valid); the account has v1 as valid.
        $import = $this->restore($fullFile, $this->other);

        $this->assertSame(0, $import->summary['assessment_moments_created']);
        $counts = $this->counts($this->other);
        $this->assertSame(1, $counts['moments']);
        $this->assertSame(1, $counts['valid']);
        $this->inTenant($this->org($this->other), fn () => $this->assertSame(
            AssessmentMomentStatus::Valid,
            AssessmentMoment::query()->firstOrFail()->status,
        ));
    }

    #[Test]
    public function a_moment_cannot_be_written_against_another_organizations_pauta(): void
    {
        $this->sourceWorld(rectify: false);
        $json = $this->sourceJson();
        $this->restore($this->fileOf($json), $this->other);

        $theirs = $this->inTenant($this->org($this->other), fn (): array => AssessmentMoment::query()->pluck('ulid')->all());
        $mine = $this->inTenant($this->org($this->teacher), fn (): array => AssessmentMoment::query()->pluck('ulid')->all());

        // The source ulid belongs to another organization: the clone has its own.
        $this->assertSame([], array_intersect($theirs, $mine));
        $this->assertCount(1, $mine);
    }
    // ------------------------------------------------------------- the blocks and the size

    #[Test]
    public function the_payloads_split_into_several_compact_blocks_and_restore_the_same_history(): void
    {
        config(['lapis.backup.sheet_block_bytes' => 40000]);
        $this->sourceWorld();
        $before = $this->history($this->teacher);
        $file = $this->exportBackup($this->teacher, $this->org($this->teacher));

        $blocks = $this->blocksOf($file);
        $this->assertGreaterThan(1, count($blocks));
        $this->assertSame(array_map(fn (int $n): string => sprintf('pautas-guardadas/%03d.json', $n), range(1, count($blocks))), array_keys($blocks));
        $this->assertSame(5, array_sum(array_map('count', $blocks)));

        $this->restore($file, $this->other);

        $this->assertSame($before, $this->history($this->other));
        $this->assertSame(5, $this->counts($this->other)['sheets']);
    }

    #[Test]
    public function a_file_that_would_pass_the_readers_limit_leaves_the_two_collections_out_whole_and_says_so(): void
    {
        config(['lapis.backup.max_uncompressed_bytes' => 1000]);
        $this->sourceWorld();
        $file = $this->exportBackup($this->teacher, $this->org($this->teacher));
        $json = $this->backupJson($file);

        $this->assertTrue($json['evaluation_sheets_omitted']);
        $this->assertSame('size', $json['evaluation_sheets_omitted_reason']);
        $this->assertArrayNotHasKey('evaluation_sheet_exports', $json);
        $this->assertArrayNotHasKey('assessment_moments', $json);
        $this->assertNotContains('evaluation_sheet_exports', $json['capabilities']);
        $this->assertNotContains('assessment_moments', $json['capabilities']);
        $this->assertSame([], $this->blocksOf($file));

        $zip = new ZipArchive;
        $zip->open($file->getPathname());
        $this->assertStringContainsString('não foram incluídos', (string) $zip->getFromName('README.txt'));
        $zip->close();

        // The importer reads it without error, restores the rest and says what did not come.
        $import = $this->restore($file, $this->other);
        $this->assertSame(0, $this->counts($this->other)['moments']);
        $this->assertSame(0, $this->counts($this->other)['sheets']);
        // B-3 (0.332.2): the snapshot is erased once the restore is done; the flag lives on in the summary.
        $this->assertNull($import->canonical_snapshot);
        $this->assertTrue($import->summary['evaluation_sheets_omitted']);
        $this->assertGreaterThan(0, $this->inTenant($this->org($this->other), fn (): int => SchoolClass::query()->count()));

        $page = $this->actingAs($this->other)->withSession(['organization_id' => $this->org($this->other)->id])
            ->get("/data-imports/{$import->ulid}")->viewData('page');
        $this->assertTrue($page['props']['dataImport']['evaluation_sheets_omitted']);
    }

    #[Test]
    public function a_file_within_the_limit_keeps_the_pautas_and_the_flag_is_false(): void
    {
        config(['lapis.backup.max_uncompressed_bytes' => 50 * 1024 * 1024]);
        $this->sourceWorld();

        $json = $this->sourceJson();

        $this->assertFalse($json['evaluation_sheets_omitted']);
        $this->assertCount(2, $json['assessment_moments']);
    }

    #[Test]
    public function an_entry_under_the_pauta_directory_with_an_unexpected_name_is_refused(): void
    {
        $this->sourceWorld(rectify: false);
        $file = $this->exportBackup($this->teacher, $this->org($this->teacher));

        foreach (['pautas-guardadas/evil.json', 'pautas-guardadas/1.json', 'pautas-guardadas/001.json.php', 'pautas-guardadas/sub/001.json'] as $name) {
            $this->subscribeOrganizationTo($this->org($this->other), 'pro');

            $this->actingAs($this->other)->withSession(['organization_id' => $this->org($this->other)->id])
                ->post('/data-imports', ['file' => $this->withEntries($file, [$name => '{}'])])
                ->assertSessionHasErrors('file');
        }

        $this->assertSame(0, DataImport::withoutGlobalScope('organization')->where('requested_by', $this->other->id)->count());
    }

    #[Test]
    public function a_pauta_whose_block_is_missing_is_refused_and_so_is_its_moment(): void
    {
        $this->sourceWorld(rectify: false);
        $file = $this->withEntries($this->exportBackup($this->teacher, $this->org($this->teacher)), ['pautas-guardadas/001.json' => null]);

        $this->restore($file, $this->other);

        $this->assertSame(0, $this->counts($this->other)['moments']);
        $this->assertSame(0, $this->counts($this->other)['sheets']);
    }

    // ------------------------------------- v27: the year-final's continuous assessment

    /** Guarda o final do ano (com a sua avaliação contínua) na última unidade, já depois do fim do ano. */
    private function yearFinalWorld(): void
    {
        $this->travelTo(Carbon::parse('2027-06-20 10:00:00'));
        $class = $this->sourceClass();
        $last = $this->inTenant($this->org($this->teacher), fn () => $class->academicYear->periods()->where('sequence', 2)->firstOrFail());
        $title = $this->inTenant($this->org($this->teacher), fn (): string => app(CaptureEvaluationSheet::class)->yearFinalTitle($class->academicYear));

        $this->actingAs($this->teacher)->post("/classes/{$class->ulid}/pauta-avaliacao/{$last->ulid}/guardar", [
            'moment_label' => $title, 'effective_at' => '2027-06-16',
        ])->assertSessionHasNoErrors()->assertRedirect();
    }

    /** @return array<string, mixed> */
    private function yearFinalRow(array $json): array
    {
        return array_values(array_filter($json['assessment_moments'], fn (array $row): bool => $row['kind'] === 'year_final'))[0];
    }

    #[Test]
    public function the_backup_carries_the_synthesis_only_of_the_year_final_and_a_restore_keeps_it_as_is(): void
    {
        $this->sourceWorld();
        $this->yearFinalWorld();
        $json = $this->sourceJson();

        $this->assertSame(57, $json['schema_version']);
        $row = $this->yearFinalRow($json);
        $this->assertNotNull($row['synthesis']);
        $this->assertSame(CanonicalPayload::hash($row['synthesis']), $row['synthesis_hash']);

        foreach ($json['assessment_moments'] as $other) {
            if ($other['kind'] !== 'year_final') {
                $this->assertNull($other['synthesis']);
                $this->assertNull($other['synthesis_hash']);
            }
        }

        $this->restore($this->fileOf($json), $this->other);

        $this->inTenant($this->org($this->other), function () use ($row): void {
            $moment = AssessmentMoment::query()->where('kind', 'year_final')->firstOrFail();
            $this->assertSame($row['synthesis_hash'], $moment->synthesis_hash);
            $this->assertTrue($moment->synthesisIsIntact());
            $this->assertSame($row['synthesis']['students'], $moment->synthesis['students']);
        });
    }

    #[Test]
    public function a_v26_file_without_the_synthesis_keys_still_restores(): void
    {
        $this->sourceWorld();
        $this->yearFinalWorld();
        $json = $this->sourceJson();
        $json['schema_version'] = 26;

        foreach ($json['assessment_moments'] as $i => $row) {
            unset($json['assessment_moments'][$i]['synthesis'], $json['assessment_moments'][$i]['synthesis_hash']);
        }

        $import = $this->restore($this->fileOf($json), $this->other);

        $this->assertSame(26, $import->source_schema_version);
        $this->assertSame(3, $this->counts($this->other)['moments']);
        $this->inTenant($this->org($this->other), function (): void {
            $this->assertNull(AssessmentMoment::query()->where('kind', 'year_final')->firstOrFail()->synthesis);
        });
    }

    #[Test]
    public function a_synthesis_that_does_not_match_its_hash_is_refused_with_its_moment(): void
    {
        $this->sourceWorld();
        $this->yearFinalWorld();
        $json = $this->sourceJson();
        $i = array_search('year_final', array_column($json['assessment_moments'], 'kind'), true);
        $json['assessment_moments'][$i]['synthesis']['students'][0]['name'] = 'Outro nome';

        $this->restore($this->fileOf($json), $this->other);

        $this->assertSame(2, $this->counts($this->other)['moments']);
        $this->assertSame(0, $this->inTenant($this->org($this->other), fn (): int => AssessmentMoment::query()->where('kind', 'year_final')->count()));
    }

    #[Test]
    public function a_synthesis_without_its_hash_is_refused_with_its_moment(): void
    {
        $this->sourceWorld();
        $this->yearFinalWorld();
        $json = $this->sourceJson();
        $i = array_search('year_final', array_column($json['assessment_moments'], 'kind'), true);
        $json['assessment_moments'][$i]['synthesis_hash'] = null;

        $this->restore($this->fileOf($json), $this->other);

        $this->assertSame(2, $this->counts($this->other)['moments']);
    }

    #[Test]
    public function a_synthesis_on_a_moment_that_is_not_a_year_final_is_refused(): void
    {
        $this->sourceWorld();
        $this->yearFinalWorld();
        $json = $this->sourceJson();
        $year = $this->yearFinalRow($json);

        foreach ($json['assessment_moments'] as $i => $row) {
            if ($row['kind'] !== 'year_final') {
                $json['assessment_moments'][$i]['synthesis'] = $year['synthesis'];
                $json['assessment_moments'][$i]['synthesis_hash'] = $year['synthesis_hash'];
            }
        }

        $this->restore($this->fileOf($json), $this->other);

        // A cadeia do final de período só se restaura por inteira: fica de fora; o final do ano entra.
        $this->assertSame(1, $this->counts($this->other)['moments']);
    }

    // -------------------------------------------------- v26: the annulled state

    /** Anula a versão válida da cadeia, com motivo, como o professor da fonte. */
    private function annulLatest(string $reason = 'Pauta guardada por engano.'): void
    {
        $class = $this->sourceClass();
        $moment = $this->inTenant($this->org($this->teacher), fn (): AssessmentMoment => AssessmentMoment::query()->where('status', 'valid')->orderByDesc('id')->firstOrFail());

        $this->actingAs($this->teacher)->post("/classes/{$class->ulid}/momentos/{$moment->ulid}/anular", ['reason' => $reason])
            ->assertSessionHasNoErrors()->assertRedirect();
    }

    #[Test]
    public function the_backup_carries_the_annulment_and_a_restore_keeps_it_without_naming_the_importer(): void
    {
        $this->sourceWorld();
        $this->annulLatest('Pauta guardada por engano.');
        $before = $this->history($this->teacher);
        $json = $this->sourceJson();

        $this->assertSame(57, $json['schema_version']);
        $annulled = array_values(array_filter($json['assessment_moments'], fn (array $row): bool => $row['status'] === 'annulled'));
        $this->assertCount(1, $annulled);
        $this->assertSame('Pauta guardada por engano.', $annulled[0]['annulment_reason']);
        $this->assertSame($this->teacher->email, $annulled[0]['annulled_by_email']);
        $this->assertNotNull($annulled[0]['annulled_at']);
        $this->assertSame(2, $annulled[0]['version']);

        $this->restore($this->fileOf($json), $this->other);

        // The same history, content and annulment included; no one is named as the annuller.
        $this->assertSame($before, $this->history($this->other));
        $this->inTenant($this->org($this->other), function (): void {
            $moments = AssessmentMoment::query()->orderBy('version')->get();
            $this->assertSame([AssessmentMomentStatus::Superseded, AssessmentMomentStatus::Annulled], $moments->map->status->all());
            $this->assertSame('Pauta guardada por engano.', $moments[1]->annulment_reason);
            $this->assertNotNull($moments[1]->annulled_at);
            $this->assertNull($moments[1]->annulled_by);
            $this->assertNull($moments[1]->confirmed_by);
        });
    }

    #[Test]
    public function the_annuller_is_kept_only_when_the_email_is_the_importing_accounts(): void
    {
        $this->sourceWorld();
        $this->annulLatest();
        $json = $this->sourceJson();

        foreach ($json['assessment_moments'] as $i => $row) {
            if ($row['status'] === 'annulled') {
                $json['assessment_moments'][$i]['annulled_by_email'] = strtoupper($this->other->email);
            }
        }

        $this->restore($this->fileOf($json), $this->other);

        $this->inTenant($this->org($this->other), function (): void {
            $this->assertSame($this->other->id, AssessmentMoment::query()->where('status', 'annulled')->firstOrFail()->annulled_by);
        });
    }

    #[Test]
    public function a_v25_file_without_the_annulment_keys_still_restores(): void
    {
        $this->sourceWorld();
        $json = $this->sourceJson();
        $json['schema_version'] = 25;

        foreach ($json['assessment_moments'] as $i => $row) {
            unset($json['assessment_moments'][$i]['annulled_at'], $json['assessment_moments'][$i]['annulled_by_email'], $json['assessment_moments'][$i]['annulment_reason']);
        }

        $import = $this->restore($this->fileOf($json), $this->other);

        $this->assertSame(25, $import->source_schema_version);
        $this->assertSame(2, $this->counts($this->other)['moments']);
        $this->assertSame(1, $this->counts($this->other)['valid']);
    }

    #[Test]
    public function a_basis_v1_without_the_rectification_block_restores(): void
    {
        $this->sourceWorld();
        $json = $this->sourceJson();

        foreach ($json['assessment_moments'] as $i => $row) {
            $basis = $row['basis'];
            unset($basis['rectification']);
            $basis['version'] = 1;
            $json['assessment_moments'][$i]['basis'] = $basis;
            $json['assessment_moments'][$i]['basis_hash'] = CanonicalPayload::hash($basis);
        }

        $this->restore($this->fileOf($json), $this->other);

        $this->assertSame(2, $this->counts($this->other)['moments']);
    }

    /**
     * @return iterable<string, array{0: callable(array<int, array<string, mixed>>): array<int, array<string, mixed>>}>
     */
    public static function brokenAnnulledChains(): iterable
    {
        $annulled = fn (array $row): array => [...$row, 'status' => 'annulled', 'superseded_at' => null,
            'annulled_at' => '2026-12-17T10:00:00+00:00', 'annulled_by_email' => null, 'annulment_reason' => 'Anulado.'];

        yield 'an annulled version beside a valid one' => [function (array $rows) use ($annulled): array {
            // v1 (superseded) becomes annulled while v2 stays valid.
            $rows[0] = $annulled($rows[0]);

            return $rows;
        }];

        yield 'an annulled version that is not the last' => [function (array $rows) use ($annulled): array {
            $rows[0] = $annulled($rows[0]);
            $rows[1] = $annulled($rows[1]);

            return $rows;
        }];

        yield 'an annulled version without a reason' => [function (array $rows): array {
            $rows[1] = [...$rows[1], 'status' => 'annulled', 'superseded_at' => null, 'annulled_at' => '2026-12-17T10:00:00+00:00', 'annulment_reason' => null];

            return $rows;
        }];

        yield 'a valid version carrying an annulment' => [function (array $rows): array {
            $rows[1] = [...$rows[1], 'annulled_at' => '2026-12-17T10:00:00+00:00', 'annulment_reason' => 'Anulado.'];

            return $rows;
        }];
    }

    /**
     * @param  callable(array<int, array<string, mixed>>): array<int, array<string, mixed>>  $break
     */
    #[Test]
    #[DataProvider('brokenAnnulledChains')]
    public function an_incoherent_annulled_chain_is_refused_whole(callable $break): void
    {
        $this->sourceWorld();
        $json = $this->sourceJson();
        $rows = array_values($json['assessment_moments']);
        usort($rows, fn (array $a, array $b): int => $a['version'] <=> $b['version']);
        $json['assessment_moments'] = $break($rows);

        $this->restore($this->fileOf($json), $this->other);

        $this->assertSame(0, $this->counts($this->other)['moments']);
    }

    // ------------------------------------------------- v52: relatórios sobre um momento (M5)

    /** Um relatório finalizado apoiado na versão em vigor do momento de `sourceWorld()`. */
    private function historicalReport(): void
    {
        $class = $this->sourceClass();
        $moment = $this->inTenant($this->org($this->teacher), fn (): AssessmentMoment => AssessmentMoment::query()->where('status', 'valid')->firstOrFail());

        $this->actingAs($this->teacher)->post('/reports', ['type' => 'class', 'class_id' => $class->id, 'moment' => $moment->ulid])
            ->assertSessionHasNoErrors()->assertRedirect();
        $report = $this->inTenant($this->org($this->teacher), fn () => Report::query()->latest('id')->firstOrFail());
        $this->actingAs($this->teacher)->post("/reports/{$report->ulid}/finalizar")->assertRedirect();
    }

    #[Test]
    public function the_reading_travels_with_the_moment_and_the_report_with_its_reference(): void
    {
        $this->sourceWorld();
        $this->historicalReport();
        $json = $this->sourceJson();

        $this->assertSame(57, $json['schema_version']);
        $valid = collect($json['assessment_moments'])->firstWhere('status', 'valid');
        $this->assertNotNull($valid['statistics']);
        $this->assertSame(CanonicalPayload::hash($valid['statistics']), $valid['statistics_hash']);
        $this->assertCount(1, $json['reports']);
        $this->assertSame($valid['ulid'], $json['reports'][0]['assessment_moment_ulid']);
        $this->assertSame('moment', $json['reports'][0]['scope_kind']);
    }

    #[Test]
    public function a_restore_brings_the_report_back_linked_to_the_same_moment_with_the_same_numbers(): void
    {
        $this->sourceWorld();
        $this->historicalReport();
        $json = $this->sourceJson();
        $reading = collect($json['assessment_moments'])->firstWhere('status', 'valid');

        $this->restore($this->fileOf($json), $this->other);

        $this->inTenant($this->org($this->other), function () use ($reading): void {
            $report = Report::query()->firstOrFail();
            $moment = AssessmentMoment::query()->where('status', 'valid')->firstOrFail();

            $this->assertSame($moment->id, $report->assessment_moment_id);
            $this->assertSame($reading['statistics_hash'], $moment->statistics_hash);
            $this->assertTrue($moment->statisticsAreIntact());
            $this->assertSame(ReportScopeKind::Moment, $report->scope_kind);
            $this->assertTrue($report->isIntact());
        });
    }

    #[Test]
    public function a_reading_that_does_not_match_its_hash_is_refused_with_its_moment(): void
    {
        $this->sourceWorld(rectify: false);
        $json = $this->sourceJson();
        $i = array_search('valid', array_column($json['assessment_moments'], 'status'), true);
        $json['assessment_moments'][$i]['statistics']['summary']['students_total'] = 999;

        $this->restore($this->fileOf($json), $this->other);

        $this->assertSame(0, $this->counts($this->other)['moments']);
    }

    #[Test]
    public function a_v51_file_without_the_reading_restores_the_moment_without_it(): void
    {
        $this->sourceWorld(rectify: false);
        $json = $this->sourceJson();
        $json['schema_version'] = 51;

        foreach ($json['assessment_moments'] as &$row) {
            unset($row['statistics'], $row['statistics_hash']);
        }
        unset($row);

        $this->restore($this->fileOf($json), $this->other);

        $this->inTenant($this->org($this->other), function (): void {
            $moment = AssessmentMoment::query()->firstOrFail();
            $this->assertNull($moment->statistics);
            $this->assertFalse($moment->hasStatistics());
        });
    }

    #[Test]
    public function a_report_whose_moment_comes_neither_in_the_file_nor_exists_is_restored_without_a_base(): void
    {
        $this->sourceWorld();
        $this->historicalReport();
        $json = $this->sourceJson();
        $json['assessment_moments'] = [];
        $json['evaluation_sheet_exports'] = [];

        $import = $this->uploadInto($this->fileOf($json), $this->other, $this->org($this->other));
        $plan = $this->inTenant($this->org($this->other), fn (): array => app(BuildImportPlan::class)
            ->build($import->canonical_snapshot ?? [], $this->org($this->other), $this->other, []));

        // A pré-visualização di-lo.
        $this->assertStringContainsString('fica sem base', (string) collect($plan['rows']['reports'])->first()['warning']);

        $this->confirmImport($import, $this->other, $this->org($this->other));

        $this->inTenant($this->org($this->other), function (): void {
            $report = Report::query()->firstOrFail();
            $this->assertNull($report->assessment_moment_id);
            // O documento finalizado não é afetado.
            $this->assertTrue($report->isIntact());
        });
    }

    #[Test]
    public function a_report_whose_moment_belongs_to_another_class_is_restored_without_a_base_and_the_preview_says_so(): void
    {
        $this->sourceWorld();
        $this->historicalReport();
        // Uma segunda turma do mesmo professor, para o ficheiro trazer duas.
        $this->inTenant($this->org($this->teacher), function (): void {
            $source = $this->sourceClass();
            $second = SchoolClass::factory()->recycle($this->org($this->teacher))->create([
                'academic_year_id' => $source->academic_year_id, 'subject_id' => $source->subject_id, 'label' => '7.º B',
            ]);
            $second->teachers()->attach($this->teacher, ['role' => 'owner']);
        });
        $json = $this->sourceJson();

        // O relatório passa a ser de outra turma do ficheiro; o momento continua a ser da 7.º A.
        $momentClassUlid = collect($json['assessment_moments'])->firstWhere('status', 'valid')['class_ulid'];
        $otherClass = collect($json['classes'])->first(fn (array $row): bool => $row['ulid'] !== $momentClassUlid);
        $this->assertNotNull($otherClass);
        $json['reports'][0]['class_ulid'] = $otherClass['ulid'];
        $json['reports'][0]['enrollment_ulid'] = null;

        $import = $this->uploadInto($this->fileOf($json), $this->other, $this->org($this->other));
        $plan = $this->inTenant($this->org($this->other), fn (): array => app(BuildImportPlan::class)
            ->build($import->canonical_snapshot ?? [], $this->org($this->other), $this->other, []));

        $warning = (string) collect($plan['rows']['reports'])->first()['warning'];
        $this->assertStringContainsString('é de outra turma: o relatório fica sem base', $warning);
        $this->assertStringNotContainsString('não vem no ficheiro', $warning);

        $this->confirmImport($import, $this->other, $this->org($this->other));

        $this->inTenant($this->org($this->other), function (): void {
            $report = Report::query()->firstOrFail();
            $this->assertNull($report->assessment_moment_id);
            $this->assertTrue($report->isIntact());
        });
    }

    #[Test]
    public function the_author_migration_goes_down_and_up_again_when_no_row_is_without_an_author(): void
    {
        $migration = require base_path('database/migrations/2026_12_04_000100_let_a_restored_sheet_or_moment_keep_an_unresolved_author.php');

        $migration->down();

        foreach (['evaluation_sheet_exports' => 'exported_by', 'assessment_moments' => 'confirmed_by'] as $table => $column) {
            $this->assertFalse(collect(Schema::getColumns($table))->firstWhere('name', $column)['nullable']);
        }

        $migration->up();

        foreach (['evaluation_sheet_exports' => 'exported_by', 'assessment_moments' => 'confirmed_by'] as $table => $column) {
            $this->assertTrue(collect(Schema::getColumns($table))->firstWhere('name', $column)['nullable']);
        }
    }
}
