<?php

namespace Tests\Feature\DataImports;

use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentStatus;
use App\Models\AuditEvent;
use App\Models\DataImport;
use App\Models\EvaluationSheetExport;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\User;
use App\Support\Hashing\CanonicalPayload;
use App\Support\Import\Backup\BackupSchemaCompatibility;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\BuildsRectificationChainBackups;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;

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

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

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
            if (in_array($key, ['ulid', 'key', 'sheet_ulid', 'interim_ulid', 'confirmed_by', 'author'], true)) {
                continue;
            }

            $out[$key] = is_array($item) ? $this->withoutIdentity($item) : $item;
        }

        return $out;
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
        $json = $this->sourceJson();

        $this->assertSame(25, BackupSchemaCompatibility::CURRENT);
        $this->assertSame(25, $json['schema_version']);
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

        foreach ($json['evaluation_sheet_exports'] as $sheet) {
            $this->assertArrayNotHasKey('file_path', $sheet);
            $this->assertSame(CanonicalPayload::hash($sheet['payload']), $sheet['payload_hash']);
        }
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
        // The Pautas themselves are intact (hash verified one by one): they restore as entries of the
        // history; only a moment the file still carries as valid takes its Pautas with it or not at all.
        $this->assertSame(3, $this->counts($this->other)['sheets']);

        $json = $this->sourceJson();
        $json['evaluation_sheet_exports'][0]['payload']['warnings'][] = 'adulterado';
        $third = User::factory()->create();
        $this->restore($this->fileOf($json), $third);
        $this->assertSame(0, $this->counts($third)['moments']);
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
}
