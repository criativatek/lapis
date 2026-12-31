<?php

namespace Tests\Feature\DataImports;

use App\Actions\DataImports\WriteDescriptors;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Organization;
use App\Models\ReportLibraryEntry;
use App\Models\User;
use App\Services\Import\Backup\BuildImportPlan;
use App\Support\Entitlements\Entitlements;
use App\Support\Import\Backup\BackupSchemaCompatibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * A BIBLIOTECA PESSOAL DE DESCRITORES na exportação pessoal e no restauro (esquema v61, P8.2).
 * Viajam os descritores do exportador (também os arquivados); os de colegas não. O restauro é só
 * para a mesma conta, privado, sem duplicar, em qualquer destino; um ficheiro v60 restaura como
 * antes. Exportação e importação REAIS. SÓ DADOS FICTÍCIOS.
 */
class DescriptorPortabilityTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private User $owner;

    private User $colleague;

    private Organization $school;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->owner = $this->plainUser('Dona dos Descritores');
        $this->colleague = $this->plainUser('Colega Fictícia');
        $this->school = $this->institution($this->owner, [$this->colleague]);

        $this->descriptor($this->owner, 'descriptor_consolidated', 'Resolve problemas de proporcionalidade', shared: true);
        $this->descriptor($this->owner, 'descriptor_guidance', 'Rever as frações equivalentes', archived: true);
        $this->descriptor($this->colleague, 'descriptor_difficulty', 'DO-COLEGA-NUNCA-VIAJA', shared: true);
    }

    private function descriptor(User $user, string $dimension, string $text, bool $shared = false, bool $archived = false): ReportLibraryEntry
    {
        return $this->inTenant($this->school, function () use ($user, $dimension, $text, $shared, $archived): ReportLibraryEntry {
            $entry = new ReportLibraryEntry;
            $entry->forceFill([
                'organization_id' => $this->school->id,
                'user_id' => $user->id,
                'created_by' => $user->id,
                'kind' => $dimension,
                'label' => $text,
                'active' => true,
                'shared_at' => $shared ? now() : null,
                'archived_at' => $archived ? now() : null,
            ])->save();

            return $entry;
        });
    }

    private function backupUpload(User $user, Organization $organization): UploadedFile
    {
        if (! app(Entitlements::class)->allowsFor($organization, 'data_backup_restore')) {
            $this->subscribeOrganizationTo($organization, 'pro');
        }

        $this->actAs($user, $organization)->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $user->id)->latest('id')->firstOrFail();

        return new UploadedFile(Storage::disk('local')->path($export->disk_path), 'backup.zip', 'application/zip', null, true);
    }

    /** @return array<string, mixed> */
    private function backupJson(UploadedFile $file): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file->getPathname()));
        $json = json_decode((string) $zip->getFromName('backup-lapis.json'), true);
        $zip->close();

        return $json;
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $mutate
     */
    private function rewriteBackup(UploadedFile $file, callable $mutate): UploadedFile
    {
        $copy = tempnam(sys_get_temp_dir(), 'lapis-descriptors-').'.zip';
        copy($file->getPathname(), $copy);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $zip->addFromString('backup-lapis.json', (string) json_encode($mutate(json_decode((string) $zip->getFromName('backup-lapis.json'), true))));
        $zip->close();

        return new UploadedFile($copy, 'backup.zip', 'application/zip', null, true);
    }

    private function restore(Organization $organization, User $actor, UploadedFile $file): DataImport
    {
        if (! app(Entitlements::class)->allowsFor($organization, 'data_backup_restore')) {
            $this->subscribeOrganizationTo($organization, 'pro');
        }

        $this->actAs($actor, $organization)->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();
        $import = DataImport::withoutGlobalScope('organization')->where('organization_id', $organization->id)->latest('id')->firstOrFail();
        $this->actAs($actor, $organization)->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();

        return $import->fresh() ?? $import;
    }

    /**
     * @return list<array{dimension: string, text: string, shared: bool, archived: bool}>
     */
    private function libraryOf(User $user, Organization $organization): array
    {
        return $this->inTenant($organization, fn (): array => ReportLibraryEntry::query()
            ->where('user_id', $user->id)
            ->orderBy('label')
            ->get()
            ->map(fn (ReportLibraryEntry $entry): array => [
                'dimension' => $entry->kind,
                'text' => $entry->label,
                'shared' => $entry->shared_at !== null,
                'archived' => $entry->archived_at !== null,
            ])
            ->all());
    }

    #[Test]
    public function the_export_is_schema_61_and_carries_only_the_exporters_descriptors(): void
    {
        $json = $this->backupJson($this->backupUpload($this->owner, $this->school));

        $this->assertSame(61, BackupSchemaCompatibility::CURRENT);
        $this->assertSame(61, $json['schema_version']);
        $this->assertContains('descriptors', $json['capabilities']);

        $rows = collect($json['descriptors'])->map(fn (array $row): array => array_diff_key($row, ['ulid' => true]))->sortBy('text')->values()->all();
        $this->assertSame([
            ['author_email' => $this->owner->email, 'dimension' => 'descriptor_consolidated', 'text' => 'Resolve problemas de proporcionalidade', 'shared' => true, 'archived' => false],
            ['author_email' => $this->owner->email, 'dimension' => 'descriptor_guidance', 'text' => 'Rever as frações equivalentes', 'shared' => false, 'archived' => true],
        ], $rows);
        $this->assertStringNotContainsString('DO-COLEGA-NUNCA-VIAJA', (string) json_encode($json, JSON_UNESCAPED_UNICODE));
        foreach ($json['descriptors'] as $row) {
            $this->assertArrayNotHasKey('user_id', $row);
            $this->assertArrayNotHasKey('organization_id', $row);
        }
    }

    #[Test]
    public function the_owner_restores_them_private_into_another_organization_and_a_second_restore_duplicates_nothing(): void
    {
        $file = $this->backupUpload($this->owner, $this->school);
        $personal = $this->owner->personalOrganization() ?? Organization::factory()->withMember($this->owner)->create(['owner_id' => $this->owner->id]);

        $import = $this->restore($personal, $this->owner, $file);

        $expected = [
            ['dimension' => 'descriptor_consolidated', 'text' => 'Resolve problemas de proporcionalidade', 'shared' => false, 'archived' => false],
            ['dimension' => 'descriptor_guidance', 'text' => 'Rever as frações equivalentes', 'shared' => false, 'archived' => true],
        ];
        $this->assertSame($expected, $this->libraryOf($this->owner, $personal));
        $this->assertSame(2, $import->summary['descriptors_created'] ?? null);

        $again = $this->restore($personal, $this->owner, $file);
        $this->assertSame($expected, $this->libraryOf($this->owner, $personal), 'Nunca em duplicado.');
        $this->assertSame(0, $again->summary['descriptors_created'] ?? null);
    }

    #[Test]
    public function an_active_descriptor_wins_over_an_archived_one_with_the_same_text(): void
    {
        // Um par antigo (antes de «escrever de novo reativa»): o arquivado tem o id mais baixo.
        $this->inTenant($this->school, fn () => ReportLibraryEntry::query()->where('label', 'Rever as frações equivalentes')->update(['label' => 'Usa vocabulário específico']));
        $this->descriptor($this->owner, 'descriptor_guidance', 'Usa vocabulário específico');
        $file = $this->backupUpload($this->owner, $this->school);
        $personal = Organization::factory()->withMember($this->owner)->create(['owner_id' => $this->owner->id]);

        $this->restore($personal, $this->owner, $file);

        $this->assertContains(
            ['dimension' => 'descriptor_guidance', 'text' => 'Usa vocabulário específico', 'shared' => false, 'archived' => false],
            $this->libraryOf($this->owner, $personal),
        );
        $this->assertCount(2, $this->libraryOf($this->owner, $personal));
    }

    #[Test]
    public function the_restore_applies_the_name_guard_and_the_limit_of_500_in_the_plan(): void
    {
        $this->descriptor($this->owner, 'descriptor_difficulty', 'Ajuda o Tavares nos passos');
        $file = $this->backupUpload($this->owner, $this->school);
        $personal = Organization::factory()->withMember($this->owner)->create(['owner_id' => $this->owner->id]);
        $class = $this->makeClass($personal, '9.º C', [$this->owner->id => 'owner']);
        $this->enrolled($personal, $class, 'Rui Tavares');

        // A conta de destino já está no máximo: os ativos ficam por restaurar; o arquivado entra.
        $this->inTenant($personal, function () use ($personal): void {
            $rows = [];
            foreach (range(1, ReportLibraryEntry::DESCRIPTORS_PERSONAL_MAX) as $index) {
                $rows[] = [
                    'ulid' => (string) Str::ulid(), 'organization_id' => $personal->id, 'user_id' => $this->owner->id,
                    'kind' => 'descriptor_consolidated', 'label' => "Cheio {$index}", 'descriptor_key' => "cheio {$index}",
                    'active' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now(),
                ];
            }
            foreach (array_chunk($rows, 100) as $chunk) {
                DB::table('report_library_entries')->insert($chunk);
            }
        });

        if (! app(Entitlements::class)->allowsFor($personal, 'data_backup_restore')) {
            $this->subscribeOrganizationTo($personal, 'pro');
        }
        $this->actAs($this->owner, $personal)->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();
        $import = DataImport::withoutGlobalScope('organization')->where('organization_id', $personal->id)->latest('id')->firstOrFail();
        $plan = $this->inTenant($personal, fn (): array => app(BuildImportPlan::class)->build($import->canonical_snapshot ?? [], $personal, $this->owner, []));

        $byText = collect($import->canonical_snapshot['descriptors'])->pluck('text', 'ulid');
        $reasons = collect($plan['rows']['descriptors'])->mapWithKeys(fn (array $row): array => [$byText[$row['ulid']] => [$row['classification'], $row['reason'] ?? null]])->all();

        $this->assertSame(['invalid', 'O descritor «Ajuda o [nome] nos passos» (Dificuldades) tem o nome de um aluno e não é restaurado: um descritor serve para vários alunos.'], $reasons['Ajuda o Tavares nos passos']);
        $this->assertSame(['invalid', 'A biblioteca já tem 500 descritores ativos: este fica por restaurar.'], $reasons['Resolve problemas de proporcionalidade']);
        $this->assertSame(['new', null], $reasons['Rever as frações equivalentes'], 'O arquivado não conta para o máximo.');
    }

    #[Test]
    public function what_the_account_already_has_is_existing_before_the_name_guard(): void
    {
        $this->descriptor($this->owner, 'descriptor_difficulty', 'Ajuda o Tavares nos passos');
        $file = $this->backupUpload($this->owner, $this->school);
        $class = $this->makeClass($this->school, '9.º C', [$this->owner->id => 'owner']);
        $this->enrolled($this->school, $class, 'Rui Tavares');

        $this->actAs($this->owner, $this->school)->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();
        $import = DataImport::withoutGlobalScope('organization')->where('organization_id', $this->school->id)->latest('id')->firstOrFail();
        $plan = $this->inTenant($this->school, fn (): array => app(BuildImportPlan::class)->build($import->canonical_snapshot ?? [], $this->school, $this->owner, []));

        $byText = collect($import->canonical_snapshot['descriptors'])->pluck('text', 'ulid');
        $classification = collect($plan['rows']['descriptors'])->mapWithKeys(fn (array $row): array => [$byText[$row['ulid']] => $row['classification']])->all();

        $this->assertSame('existing', $classification['Ajuda o Tavares nos passos']);
    }

    #[Test]
    public function the_writer_rechecks_after_the_lock_and_leaves_out_only_the_conflicting_row(): void
    {
        $personal = Organization::factory()->withMember($this->owner)->create(['owner_id' => $this->owner->id]);
        $rows = [
            ['ulid' => '01JQ0000000000000000000001', 'classification' => 'new', 'reason' => null, 'preserve_ulid' => true],
            ['ulid' => '01JQ0000000000000000000002', 'classification' => 'new', 'reason' => null, 'preserve_ulid' => true],
        ];
        $canonical = [
            ['ulid' => '01JQ0000000000000000000001', 'author_email' => $this->owner->email, 'dimension' => 'descriptor_guidance', 'text' => 'Criado noutro separador', 'shared' => false, 'archived' => false],
            ['ulid' => '01JQ0000000000000000000002', 'author_email' => $this->owner->email, 'dimension' => 'descriptor_guidance', 'text' => 'Só no ficheiro', 'shared' => false, 'archived' => false],
        ];

        // Entre o plano e a escrita, o mesmo descritor nasceu noutro separador.
        $this->inTenant($personal, function () use ($personal): void {
            $entry = new ReportLibraryEntry;
            $entry->forceFill(['organization_id' => $personal->id, 'user_id' => $this->owner->id, 'kind' => 'descriptor_guidance', 'label' => 'criado noutro separador', 'active' => true])->save();
        });

        $writer = app(WriteDescriptors::class);
        $created = $this->inTenant($personal, fn (): int => $writer->write($rows, $canonical, $personal, $this->owner));

        $this->assertSame(1, $created);
        $this->assertSame([['ulid' => '01JQ0000000000000000000001', 'reason' => 'Este descritor já está na biblioteca: não foi restaurado outra vez.']], $writer->skipped);
        $this->assertEqualsCanonicalizing(['criado noutro separador', 'Só no ficheiro'], array_column($this->libraryOf($this->owner, $personal), 'text'));
    }

    #[Test]
    public function another_account_never_receives_someone_elses_descriptors(): void
    {
        $file = $this->backupUpload($this->owner, $this->school);
        $stranger = User::factory()->create(['email' => 'outra-conta@example.test']);
        $strangerOrganization = $stranger->personalOrganization();

        $this->restore($strangerOrganization, $stranger, $file);

        $this->assertSame([], $this->libraryOf($stranger, $strangerOrganization));
    }

    #[Test]
    public function a_schema_60_file_without_descriptors_restores_as_before(): void
    {
        $file = $this->rewriteBackup($this->backupUpload($this->owner, $this->school), function (array $json): array {
            $json['schema_version'] = 60;
            unset($json['descriptors']);
            $json['capabilities'] = array_values(array_diff($json['capabilities'], ['descriptors']));

            return $json;
        });
        $personal = $this->owner->personalOrganization() ?? Organization::factory()->withMember($this->owner)->create(['owner_id' => $this->owner->id]);

        $import = $this->restore($personal, $this->owner, $file);

        $this->assertSame(60, $import->source_schema_version);
        $this->assertSame([], $this->libraryOf($this->owner, $personal));
    }
}
