<?php

namespace Tests\Feature\HigherEducation\Concerns;

use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Organization;
use App\Models\User;
use App\Services\Import\Backup\BuildImportPlan;
use App\Support\Entitlements\Entitlements;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

/**
 * Exportar, adulterar, «envelhecer» e restaurar uma cópia de segurança pelo MESMO caminho HTTP que a
 * docente usa. Só dados fictícios.
 */
trait RestoresHigherEducationBackups
{
    protected function backupUpload(User $teacher, Organization $organization): UploadedFile
    {
        $this->actAs($teacher, $organization)->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $teacher->id)->latest('id')->firstOrFail();

        return new UploadedFile(Storage::disk('local')->path($export->disk_path), 'backup.zip', 'application/zip', null, true);
    }

    /** @return array<string, mixed> */
    protected function backupJson(UploadedFile $file): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file->getPathname()));
        $json = json_decode((string) $zip->getFromName('backup-lapis.json'), true);
        $zip->close();

        /** @var array<string, mixed> $json */
        return $json;
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>|null  $mutate
     */
    protected function uploadBackup(UploadedFile $file, User $destinationActor, Organization $destination, ?callable $mutate = null): DataImport
    {
        $copy = tempnam(sys_get_temp_dir(), 'lapis-higher-').'.zip';
        copy($file->getPathname(), $copy);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $json = $this->backupJson($file);
        $zip->addFromString('backup-lapis.json', (string) json_encode($mutate === null ? $json : $mutate($json)));
        $zip->close();

        if (! app(Entitlements::class)->allowsFor($destination, 'data_backup_restore')) {
            $this->subscribeOrganizationTo($destination, 'pro');
        }

        $this->actAs($destinationActor, $destination)->post('/data-imports', ['file' => new UploadedFile($copy, 'backup.zip', 'application/zip', null, true)])->assertSessionHasNoErrors();

        return DataImport::withoutGlobalScope('organization')->where('organization_id', $destination->id)->where('requested_by', $destinationActor->id)->latest('id')->firstOrFail();
    }

    /**
     * @return array{rows: array<string, array<int, array<string, mixed>>>, counts: array<string, array<string, int>>, can_confirm: bool}
     */
    protected function planOf(DataImport $import, User $actor, Organization $organization): array
    {
        return $this->inTenant($organization, fn (): array => app(BuildImportPlan::class)->build($import->canonical_snapshot ?? [], $organization, $actor, []));
    }

    protected function confirmImport(DataImport $import, User $actor, Organization $organization): void
    {
        $this->actAs($actor, $organization)->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();
    }

    /** @return array{User, Organization} */
    protected function cleanDestination(string $name): array
    {
        $actor = User::factory()->create(['name' => $name]);

        return [$actor, $actor->personalOrganization()];
    }

    /**
     * Um ficheiro como o de uma versão anterior o escreveria: sem o que o esquema 57 acrescentou;
     * abaixo de 56, também sem o que o 56 acrescentou (e, de 54 para baixo, sem o nível e a instituição dos anos nem o módulo).
     *
     * @param  array<string, mixed>  $json
     * @return array<string, mixed>
     */
    protected function downgradeBackup(array $json, int $version): array
    {
        $json['schema_version'] = $version;

        // Sem o que o esquema 57 (Fase 1 dos registos) acrescentou.
        foreach (['record_material_preferences', 'evidence_record_consequences'] as $collection) {
            unset($json[$collection]);
        }
        $json['capabilities'] = array_values(array_diff($json['capabilities'], ['record_material_preferences', 'evidence_record_consequences']));

        foreach ($json['evidence_records'] ?? [] as $index => $row) {
            unset($json['evidence_records'][$index]['unavailability_reason'], $json['evidence_records'][$index]['quick_phrases'], $json['evidence_records'][$index]['lesson_ulid'], $json['evidence_records'][$index]['materials'], $json['evidence_records'][$index]['severity_scheme']);
        }

        if ($version >= 56) {
            return $json;
        }

        unset($json['higher_education_score_events']);
        $json['capabilities'] = array_values(array_diff($json['capabilities'], ['higher_education_score_events']));

        foreach ($json['academic_years'] as $index => $year) {
            unset($json['academic_years'][$index]['institution_key']);
        }

        foreach (['classes', 'academic_periods', 'assessment_profiles', 'reports'] as $domain) {
            foreach ($json[$domain] ?? [] as $index => $row) {
                unset($json[$domain][$index]['academic_year_ulid']);
            }
        }

        foreach ($json['higher_education_regimes'] ?? [] as $index => $row) {
            unset($json['higher_education_regimes'][$index]['revision']);
        }

        if ($version <= 54) {
            $tables = ['higher_education_regimes', 'higher_education_components', 'higher_education_component_scores', 'higher_education_improvements', 'higher_education_exam_attempts'];

            foreach ($json['academic_years'] as $index => $year) {
                unset($json['academic_years'][$index]['education_level'], $json['academic_years'][$index]['institution_name']);
            }

            foreach ($tables as $table) {
                unset($json[$table]);
            }

            $json['capabilities'] = array_values(array_diff($json['capabilities'], $tables));
        }

        return $json;
    }
}
