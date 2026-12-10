<?php

namespace Tests\Feature\DataImports;

use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\ProfileVersionStatus;
use App\Models\Scale;
use App\Models\Subject;
use App\Models\User;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Assessment\ArchiveAssessmentProfile;
use App\Services\Assessment\ProfileBuilder;
use App\Support\Import\Backup\BackupSchemaCompatibility;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;
use ZipArchive;

/**
 * Schema v30: um perfil arquivado continua arquivado depois de um restauro, e um
 * arquivo anterior (sem o campo) restaura como antes — nada arquivado.
 */
class ArchivedProfilePortabilityTest extends TestCase
{
    use RefreshDatabase;
    use SubscribesOrganizations;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->teacher = User::factory()->create();
    }

    private function inTenant(User $user, callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($user->personalOrganization(), $callback);
    }

    /** Dois perfis disponíveis; o segundo fica arquivado. */
    private function scenario(): void
    {
        $this->inTenant($this->teacher, function (): void {
            $organization = $this->teacher->personalOrganization();
            $year = AcademicYear::factory()->recycle($organization)->create(['label' => '2025/2026', 'starts_on' => '2025-09-01', 'ends_on' => '2026-08-31']);
            $scaleId = Scale::where('name', 'Escala 1 a 5')->firstOrFail()->id;

            foreach (['Perfil ativo fictício' => 'Matemática Fictícia', 'Perfil arquivado fictício' => 'Física Fictícia'] as $name => $subjectName) {
                $subject = Subject::factory()->recycle($organization)->create(['name' => $subjectName]);
                $profile = app(ProfileBuilder::class)->create(
                    ['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'name' => $name, 'description' => null],
                    $scaleId,
                    [['name' => 'Leitura', 'weight' => 50], ['name' => 'Escrita', 'weight' => 50]],
                    ['7.º'],
                );
                app(ActivateProfileVersion::class)->activate($profile->draftVersion(), $this->teacher);
            }

            app(ArchiveAssessmentProfile::class)->archiveProfile(
                AssessmentProfile::where('name', 'Perfil arquivado fictício')->firstOrFail(),
                $this->teacher,
            );
        });
    }

    private function backupUpload(): UploadedFile
    {
        $organization = $this->teacher->personalOrganization();
        $this->actingAs($this->teacher)->withSession(['organization_id' => $organization->id])->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $this->teacher->id)->latest('id')->firstOrFail();

        return new UploadedFile(Storage::disk('local')->path($export->disk_path), 'backup.zip', 'application/zip', null, true);
    }

    /** @return array<string, mixed> */
    private function backupJson(UploadedFile $file): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file->getPathname()));
        $json = json_decode((string) $zip->getFromName('backup-lapis.json'), true);
        $zip->close();

        /** @var array<string, mixed> $json */
        return $json;
    }

    /** @param  callable(array<string, mixed>): array<string, mixed>  $mutate */
    private function rewrite(UploadedFile $file, callable $mutate): UploadedFile
    {
        $copy = tempnam(sys_get_temp_dir(), 'lapis-archived-profile-').'.zip';
        copy($file->getPathname(), $copy);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $json = $mutate(json_decode((string) $zip->getFromName('backup-lapis.json'), true));
        $zip->addFromString('backup-lapis.json', (string) json_encode($json));
        $zip->close();

        return new UploadedFile($copy, 'backup.zip', 'application/zip', null, true);
    }

    private function restoreInto(User $destination, UploadedFile $file): void
    {
        $organization = $destination->personalOrganization();
        $this->subscribeOrganizationTo($organization, 'pro');

        $this->actingAs($destination)->withSession(['organization_id' => $organization->id])
            ->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();
        $import = DataImport::withoutGlobalScope('organization')->where('organization_id', $organization->id)->latest('id')->firstOrFail();

        $this->actingAs($destination)->withSession(['organization_id' => $organization->id])
            ->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();
    }

    /** @return array{archived: bool, current: bool, status: ProfileVersionStatus|null} */
    private function stateIn(User $user, string $name): array
    {
        return $this->inTenant($user, function () use ($name): array {
            $profile = AssessmentProfile::where('name', $name)->firstOrFail();

            return [
                'archived' => $profile->archived_at !== null,
                'current' => $profile->current_version_id !== null,
                'status' => $profile->currentVersion?->status,
            ];
        });
    }

    #[Test]
    public function the_backup_carries_the_archived_state_and_a_restore_keeps_the_profile_archived(): void
    {
        $this->scenario();
        $file = $this->backupUpload();
        $json = $this->backupJson($file);

        $this->assertSame(38, BackupSchemaCompatibility::CURRENT);
        $this->assertSame(38, $json['schema_version']);

        $rows = collect($json['assessment_profiles'])->keyBy('name');
        $this->assertNull($rows['Perfil ativo fictício']['archived_at']);
        $this->assertNotNull($rows['Perfil arquivado fictício']['archived_at']);

        $destination = User::factory()->create();
        $this->restoreInto($destination, $file);

        // Arquivado continua arquivado; nada se perdeu — a versão continua disponível, só não é sugerida.
        $this->assertSame(['archived' => true, 'current' => true, 'status' => ProfileVersionStatus::Active], $this->stateIn($destination, 'Perfil arquivado fictício'));
        $this->assertSame(['archived' => false, 'current' => true, 'status' => ProfileVersionStatus::Active], $this->stateIn($destination, 'Perfil ativo fictício'));
    }

    #[Test]
    public function a_backup_without_the_field_restores_nothing_as_archived(): void
    {
        $this->scenario();
        $legacy = $this->rewrite($this->backupUpload(), function (array $json): array {
            $json['schema_version'] = 29;
            $json['assessment_profiles'] = array_map(function (array $row): array {
                unset($row['archived_at']);

                return $row;
            }, $json['assessment_profiles']);

            return $json;
        });

        $destination = User::factory()->create();
        $this->restoreInto($destination, $legacy);

        $this->assertFalse($this->stateIn($destination, 'Perfil arquivado fictício')['archived']);
        $this->assertFalse($this->stateIn($destination, 'Perfil ativo fictício')['archived']);
    }

    #[Test]
    public function a_retired_version_travels_and_stays_retired(): void
    {
        $this->scenario();
        $this->inTenant($this->teacher, fn () => app(ArchiveAssessmentProfile::class)->archiveAvailableVersion(
            AssessmentProfile::where('name', 'Perfil ativo fictício')->firstOrFail(),
            $this->teacher,
        ));

        $destination = User::factory()->create();
        $this->restoreInto($destination, $this->backupUpload());

        $state = $this->stateIn($destination, 'Perfil ativo fictício');
        $this->assertFalse($state['current']);
        $retired = $this->inTenant($destination, fn () => AssessmentProfile::where('name', 'Perfil ativo fictício')->firstOrFail()->versions()->firstOrFail()->status);
        $this->assertSame(ProfileVersionStatus::Retired, $retired);
    }
}
