<?php

namespace Tests\Feature\DataImports;

use App\Models\AssessmentMoment;
use App\Models\DataImport;
use App\Models\EvaluationSheetExport;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Hashing\CanonicalPayload;
use App\Support\Import\Backup\BackupSchemaCompatibility;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\BuildsRectificationChainBackups;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;
use ZipArchive;

/**
 * Schema v28 (E08, conclusão) — as pautas de um momento personalizado com intervalo
 * viajam com as duas datas, coerentes com o conteúdo congelado e com o momento.
 *
 * O relógio fixa-se ANTES de qualquer dado.
 */
class CustomIntervalPortabilityTest extends TestCase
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

    /** Um momento de intervalo e um da unidade, para se distinguirem no ficheiro. */
    private function sourceWorld(): void
    {
        $class = $this->sourceClass();
        $period = $this->inTenant($this->org($this->teacher), fn () => $class->academicYear->periods()->where('sequence', 1)->firstOrFail());
        $url = "/classes/{$class->ulid}/pauta-avaliacao/{$period->ulid}/guardar";

        $this->actingAs($this->teacher)->post($url, [
            'moment_label' => 'Revisão de outubro', 'interval_starts_on' => '2026-10-01', 'interval_ends_on' => '2026-10-31',
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->teacher)->post($url, [
            'moment_label' => 'Conselho de Turma', 'effective_at' => '2026-12-10',
        ])->assertSessionHasNoErrors();
    }

    /**
     * O ficheiro tal como se lê, com o payload de cada pauta posto na sua linha (no zip viaja
     * num bloco à parte): assim um teste pode alterar um payload e o seu hash.
     *
     * @return array<string, mixed>
     */
    private function sourceJson(): array
    {
        $file = $this->exportBackup($this->teacher, $this->org($this->teacher));
        $json = $this->backupJson($file);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file->getPathname()));

        foreach ($json['evaluation_sheet_exports'] as $i => $row) {
            $block = json_decode((string) $zip->getFromName($row['payload_block']), true);
            $json['evaluation_sheet_exports'][$i]['payload'] = $block[$row['ulid']];
            unset($json['evaluation_sheet_exports'][$i]['payload_block']);
        }

        $zip->close();

        return $json;
    }

    /** @param  array<string, mixed>  $json */
    private function fileOf(array $json): UploadedFile
    {
        return $this->rewriteBackup($this->exportBackup($this->teacher, $this->org($this->teacher)), fn (array $old): array => $json);
    }

    private function restore(UploadedFile $file, User $actor): DataImport
    {
        $import = $this->uploadInto($file, $actor, $this->org($actor));
        $this->confirmImport($import, $actor, $this->org($actor));

        return $import->refresh();
    }

    /** @return array<string, int> */
    private function counts(User $user): array
    {
        return $this->inTenant($this->org($user), fn (): array => [
            'moments' => AssessmentMoment::query()->count(),
            'sheets' => EvaluationSheetExport::query()->count(),
            'interval_sheets' => EvaluationSheetExport::query()->whereNotNull('interval_starts_on')->count(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $json
     * @return list<array<string, mixed>>
     */
    private function intervalSheets(array $json): array
    {
        return array_values(array_filter($json['evaluation_sheet_exports'], fn (array $sheet): bool => $sheet['interval_starts_on'] !== null));
    }

    #[Test]
    public function the_backup_carries_the_interval_of_the_readings_and_only_of_them(): void
    {
        $this->sourceWorld();
        $json = $this->sourceJson();

        $this->assertSame(37, BackupSchemaCompatibility::CURRENT);
        $this->assertSame(37, $json['schema_version']);
        $this->assertCount(4, $json['evaluation_sheet_exports']);

        $intervals = $this->intervalSheets($json);
        $this->assertCount(2, $intervals);

        foreach ($intervals as $sheet) {
            $this->assertSame('2026-10-01', $sheet['interval_starts_on']);
            $this->assertSame('2026-10-31', $sheet['interval_ends_on']);
            $this->assertSame('2026-10-01', $sheet['payload']['interval']['starts_on']);
        }

        foreach ($json['evaluation_sheet_exports'] as $sheet) {
            if ($sheet['interval_starts_on'] === null) {
                $this->assertNull($sheet['interval_ends_on']);
                $this->assertArrayNotHasKey('interval', $sheet['payload']);
            }
        }

        $custom = collect($json['assessment_moments'])->firstWhere('label', 'Revisão de outubro');
        $this->assertSame('custom', $custom['kind']);
        $this->assertSame('2026-10-31', $custom['reference_date']);
        $this->assertSame('2026-10-01', $custom['interval_starts_on']);
        $this->assertSame('2026-10-31', $custom['interval_ends_on']);
    }

    #[Test]
    public function a_restore_leaves_the_interval_pautas_as_they_were(): void
    {
        $this->sourceWorld();
        $json = $this->sourceJson();
        $sourceCounts = $this->counts($this->teacher);

        $this->restore($this->fileOf($json), $this->other);

        $this->assertSame($sourceCounts, $this->counts($this->other));
        $this->assertSame(2, $sourceCounts['interval_sheets']);

        $this->inTenant($this->org($this->other), function () use ($json): void {
            $moment = AssessmentMoment::query()->where('label', 'Revisão de outubro')->with(['periodSheet', 'accumulatedSheet'])->firstOrFail();

            $this->assertSame('custom', $moment->kind->value);
            $this->assertSame('2026-10-01', $moment->periodSheet->interval_starts_on->toDateString());
            $this->assertSame('2026-10-31', $moment->accumulatedSheet->interval_ends_on->toDateString());
            $this->assertTrue($moment->periodSheet->isIntact());
            $this->assertTrue($moment->periodSheet->hasCustomInterval());
            $this->assertEqualsCanonicalizing(
                array_column($json['evaluation_sheet_exports'], 'payload_hash'),
                EvaluationSheetExport::query()->pluck('payload_hash')->all(),
            );

            $unit = AssessmentMoment::query()->where('label', 'Conselho de Turma')->with('periodSheet')->firstOrFail();
            $this->assertNull($unit->periodSheet->interval_starts_on);
        });
    }

    #[Test]
    public function a_v27_file_without_the_interval_keys_still_restores_as_unit_pautas(): void
    {
        $this->sourceWorld();
        $json = $this->sourceJson();
        $json['schema_version'] = 27;

        // Um backup v27 não conhecia momentos de intervalo: fica só o da unidade.
        $json['assessment_moments'] = array_values(array_filter($json['assessment_moments'], fn (array $row): bool => $row['label'] === 'Conselho de Turma'));
        $keep = [$json['assessment_moments'][0]['period_sheet_ulid'], $json['assessment_moments'][0]['accumulated_sheet_ulid']];
        $json['evaluation_sheet_exports'] = array_values(array_filter($json['evaluation_sheet_exports'], fn (array $sheet): bool => in_array($sheet['ulid'], $keep, true)));

        foreach ($json['evaluation_sheet_exports'] as $i => $sheet) {
            unset($json['evaluation_sheet_exports'][$i]['interval_starts_on'], $json['evaluation_sheet_exports'][$i]['interval_ends_on']);
        }

        $import = $this->restore($this->fileOf($json), $this->other);

        $this->assertSame(27, $import->source_schema_version);
        $this->assertSame(['moments' => 1, 'sheets' => 2, 'interval_sheets' => 0], $this->counts($this->other));
    }

    #[Test]
    public function an_interval_that_is_not_both_dates_or_is_inverted_is_refused_with_its_moment(): void
    {
        $this->sourceWorld();
        $json = $this->sourceJson();

        foreach ([
            fn (array &$sheet) => $sheet['interval_ends_on'] = null,
            fn (array &$sheet) => $sheet['interval_starts_on'] = '2026-11-15',
            fn (array &$sheet) => $sheet['interval_starts_on'] = 'ontem',
        ] as $tamper) {
            $broken = $json;

            foreach ($broken['evaluation_sheet_exports'] as $i => $sheet) {
                if ($sheet['interval_starts_on'] !== null && $sheet['scope'] === 'period') {
                    $tamper($broken['evaluation_sheet_exports'][$i]);
                }
            }

            $this->restore($this->fileOf($broken), $this->other);

            // O momento de intervalo não volta; o da unidade sim.
            $this->assertSame(['moments' => 1, 'sheets' => 2, 'interval_sheets' => 0], $this->counts($this->other));
            $this->inTenant($this->org($this->other), function (): void {
                AssessmentMoment::query()->delete();
                EvaluationSheetExport::query()->delete();
            });
        }
    }

    #[Test]
    public function an_interval_that_disagrees_with_the_frozen_payload_is_refused(): void
    {
        $this->sourceWorld();
        $json = $this->sourceJson();

        foreach ($json['evaluation_sheet_exports'] as $i => $sheet) {
            if ($sheet['interval_starts_on'] !== null && $sheet['scope'] === 'period') {
                $json['evaluation_sheet_exports'][$i]['interval_ends_on'] = '2026-11-30';
            }
        }

        $this->restore($this->fileOf($json), $this->other);

        $this->assertSame(['moments' => 1, 'sheets' => 2, 'interval_sheets' => 0], $this->counts($this->other));
    }

    #[Test]
    public function a_payload_that_says_interval_while_the_columns_say_none_is_refused(): void
    {
        $this->sourceWorld();
        $json = $this->sourceJson();

        foreach ($json['evaluation_sheet_exports'] as $i => $sheet) {
            if ($sheet['interval_starts_on'] !== null) {
                $json['evaluation_sheet_exports'][$i]['interval_starts_on'] = null;
                $json['evaluation_sheet_exports'][$i]['interval_ends_on'] = null;
            }
        }

        $this->restore($this->fileOf($json), $this->other);

        $this->assertSame(['moments' => 1, 'sheets' => 2, 'interval_sheets' => 0], $this->counts($this->other));
    }

    #[Test]
    public function a_moment_with_interval_pautas_must_be_custom_and_carry_the_same_interval(): void
    {
        $this->sourceWorld();

        foreach ([
            fn (array &$row) => $row['kind'] = 'period_final',
            fn (array &$row) => $row['interval_starts_on'] = '2026-10-02',
            fn (array &$row) => $row['reference_date'] = '2026-10-30',
        ] as $tamper) {
            $json = $this->sourceJson();

            foreach ($json['assessment_moments'] as $i => $row) {
                if ($row['label'] === 'Revisão de outubro') {
                    $tamper($json['assessment_moments'][$i]);
                }
            }

            $this->restore($this->fileOf($json), $this->other);

            // Nada do momento de intervalo (nem as suas pautas); o da unidade restaura-se.
            $this->assertSame(['moments' => 1, 'sheets' => 2, 'interval_sheets' => 0], $this->counts($this->other));
            $this->inTenant($this->org($this->other), function (): void {
                AssessmentMoment::query()->delete();
                EvaluationSheetExport::query()->delete();
            });
        }
    }

    #[Test]
    public function the_two_pautas_of_a_moment_must_share_the_interval(): void
    {
        $this->sourceWorld();
        $json = $this->sourceJson();

        foreach ($json['evaluation_sheet_exports'] as $i => $sheet) {
            if ($sheet['interval_starts_on'] !== null && $sheet['scope'] === 'accumulated') {
                $json['evaluation_sheet_exports'][$i]['interval_starts_on'] = '2026-10-02';
                $json['evaluation_sheet_exports'][$i]['payload']['interval']['starts_on'] = '2026-10-02';
                $json['evaluation_sheet_exports'][$i]['payload_hash'] = CanonicalPayload::hash($json['evaluation_sheet_exports'][$i]['payload']);
            }
        }

        $this->restore($this->fileOf($json), $this->other);

        $this->assertSame(['moments' => 1, 'sheets' => 2, 'interval_sheets' => 0], $this->counts($this->other));
    }
}
