<?php

namespace Tests\Feature\DataImports;

use App\Actions\Interventions\CreateIntervention;
use App\Models\AcademicYear;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\LegalMappingSource;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\SupportMeasureCode;
use App\Models\SupportMeasureLevel;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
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
 * Schema v31 — as medidas com os códigos de 2027 e a estampa
 * `pt-inclusive-education-2027` viajam e restauram-se tal como estão; uma
 * medida de 2026 continua sob a redação de 2018 mesmo restaurada em 2027; e uma
 * linha com um código que esta versão não conhece fica de fora, REPORTADA, em
 * vez de ser gravada.
 */
class LegalFramework2027PortabilityTest extends TestCase
{
    use RefreshDatabase;
    use SubscribesOrganizations;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-02-10 10:00:00');
        Storage::fake('local');
        $this->teacher = User::factory()->create();
        $this->scenario();
    }

    private function inOrganization(Organization $organization, callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($organization, $callback);
    }

    /** Uma medida de 2026 (redação de 2018) e duas de 2027, sobre a mesma turma. */
    private function scenario(): void
    {
        $this->inOrganization($this->teacher->personalOrganization(), function (): void {
            $organization = $this->teacher->personalOrganization();
            $year = AcademicYear::factory()->recycle($organization)->create([
                'label' => '2026/2027', 'starts_on' => '2026-09-01', 'ends_on' => '2027-08-31',
            ]);
            $subject = Subject::factory()->recycle($organization)->create(['name' => 'Matemática']);
            $class = SchoolClass::factory()->recycle($organization)->create([
                'academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => '7.º A medidas',
            ]);
            $class->teachers()->attach($this->teacher, ['role' => 'owner']);

            $make = function (string $startedOn, SupportMeasureCode $code, SupportMeasureLevel $level, string $stamp) use ($class): void {
                app(CreateIntervention::class)->create(
                    class: $class,
                    attributes: [
                        'target_type' => InterventionTargetType::SchoolClass,
                        'intervention_type' => InterventionType::Other,
                        'intervention_type_label' => $code->label(),
                        'domain_relation' => InterventionDomainRelation::None,
                        'title' => $code->label(),
                        'description' => 'Medida '.$code->value,
                        'description_source' => InterventionDescriptionSource::Manual,
                        'status' => InterventionStatus::New,
                        'started_on' => $startedOn,
                        'available_for_reports' => true,
                        'include_in_report' => true,
                        'support_measure_level' => $level,
                        'support_measure_code' => $code,
                        'legal_mapping_source' => LegalMappingSource::Manual,
                        'legal_framework_code' => $stamp,
                    ],
                    supportMeasures: [['level' => $level->value, 'code' => $code->value]],
                    participantIds: [],
                    createdBy: $this->teacher,
                );
            };

            $make('2026-12-14', SupportMeasureCode::IndividualTransitionPlan, SupportMeasureLevel::Additional, 'pt-inclusive-education-2018');
            $make('2027-01-12', SupportMeasureCode::PsychopedagogicalTutoring, SupportMeasureLevel::Universal, 'pt-inclusive-education-2027');
            $make('2027-01-13', SupportMeasureCode::AdditionalDifferentiatedCurricularPaths, SupportMeasureLevel::Additional, 'pt-inclusive-education-2027');
        });
    }

    #[Test]
    public function measures_of_both_wordings_survive_an_export_and_a_restore_untouched(): void
    {
        $backup = $this->backupUpload();
        $json = $this->backupJson($backup);

        $this->assertSame(37, $json['schema_version']);
        $this->assertSame(BackupSchemaCompatibility::CURRENT, $json['schema_version']);

        $byCode = collect($json['interventions'])->keyBy('support_measure_code');
        $this->assertSame('pt-inclusive-education-2018', $byCode['individual_transition_plan']['legal_framework_code']);
        $this->assertSame('pt-inclusive-education-2027', $byCode['psychopedagogical_tutoring']['legal_framework_code']);
        $this->assertSame('pt-inclusive-education-2027', $byCode['psychopedagogical_tutoring']['support_measures'][0]['legal_framework_code']);

        $colleague = User::factory()->create(['email' => 'colega-2027@example.test']);
        $destination = $colleague->personalOrganization();
        $this->confirmAs($destination, $colleague, $this->uploadIntoAs($destination, $colleague, $backup));

        $this->inOrganization($destination, function (): void {
            $restored = Intervention::with('supportMeasures')->get()->keyBy(fn (Intervention $intervention) => $intervention->support_measure_code->value);

            $this->assertCount(3, $restored);

            // Copied as they were: the 2026 measure is NOT re-stamped by being
            // restored in 2027, and keeps the level it was recorded at.
            $this->assertSame('pt-inclusive-education-2018', $restored['individual_transition_plan']->legal_framework_code);
            $this->assertSame(SupportMeasureLevel::Additional, $restored['individual_transition_plan']->support_measure_level);
            $this->assertSame('pt-inclusive-education-2018', $restored['individual_transition_plan']->supportMeasures->sole()->legal_framework_code);

            $this->assertSame('pt-inclusive-education-2027', $restored['psychopedagogical_tutoring']->legal_framework_code);
            $this->assertSame(SupportMeasureLevel::Universal, $restored['psychopedagogical_tutoring']->support_measure_level);

            $this->assertSame(SupportMeasureLevel::Additional, $restored['additional_differentiated_curricular_paths']->support_measure_level);
            $this->assertSame(
                SupportMeasureCode::AdditionalDifferentiatedCurricularPaths,
                $restored['additional_differentiated_curricular_paths']->supportMeasures->sole()->support_measure_code,
            );
        });
    }

    #[Test]
    public function a_row_with_a_code_this_version_does_not_know_is_reported_and_left_out_not_stored(): void
    {
        $tampered = $this->rewriteBackup($this->backupUpload(), function (array $json): array {
            foreach ($json['interventions'] as $index => $row) {
                if ($row['support_measure_code'] === 'psychopedagogical_tutoring') {
                    // What a LATER wording of the law might add.
                    $json['interventions'][$index]['support_measure_code'] = 'a_measure_from_2029';
                    $json['interventions'][$index]['support_measures'][0]['code'] = 'a_measure_from_2029';
                }
            }

            return $json;
        });

        $colleague = User::factory()->create(['email' => 'colega-desconhecido@example.test']);
        $destination = $colleague->personalOrganization();
        $import = $this->uploadIntoAs($destination, $colleague, $tampered);

        // Reported, line by line, in the plan the teacher sees before confirming.
        $this->actingAs($colleague)->withSession(['organization_id' => $destination->id])
            ->get("/data-imports/{$import->ulid}")
            ->assertInertia(fn ($page) => $page
                ->where('plan.counts.interventions.invalid', 1)
                ->where('plan.counts.interventions.new', 2));

        $this->confirmAs($destination, $colleague, $import);

        $this->inOrganization($destination, function (): void {
            $codes = Intervention::query()->pluck('support_measure_code')->map(fn ($code) => $code->value)->sort()->values()->all();

            $this->assertSame(['additional_differentiated_curricular_paths', 'individual_transition_plan'], $codes);
        });
    }

    #[Test]
    public function a_backup_without_any_2027_code_restores_exactly_as_before(): void
    {
        $legacy = $this->rewriteBackup($this->backupUpload(), function (array $json): array {
            $json['schema_version'] = 30;
            $json['interventions'] = array_values(array_filter(
                $json['interventions'],
                fn (array $row) => $row['support_measure_code'] === 'individual_transition_plan',
            ));

            return $json;
        });

        $colleague = User::factory()->create(['email' => 'colega-v30@example.test']);
        $destination = $colleague->personalOrganization();
        $this->assertSame(BackupSchemaCompatibility::LegacyCompatible, BackupSchemaCompatibility::for(30));
        $this->confirmAs($destination, $colleague, $this->uploadIntoAs($destination, $colleague, $legacy));

        $this->inOrganization($destination, function (): void {
            $this->assertSame(['individual_transition_plan'], Intervention::query()->get()->map(fn (Intervention $row) => $row->support_measure_code->value)->all());
        });
    }

    // ------------------------------------------------------------------ helpers

    /** @return array<string, mixed> */
    private function backupJson(UploadedFile $file): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file->getPathname()));
        $json = json_decode((string) $zip->getFromName('backup-lapis.json'), true);
        $zip->close();

        return $json;
    }

    private function backupUpload(): UploadedFile
    {
        $organization = $this->teacher->personalOrganization();
        $this->actingAs($this->teacher)->withSession(['organization_id' => $organization->id])
            ->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $this->teacher->id)->latest('id')->firstOrFail();

        return new UploadedFile(Storage::disk('local')->path($export->disk_path), 'backup.zip', 'application/zip', null, true);
    }

    private function uploadIntoAs(Organization $organization, User $actor, UploadedFile $file): DataImport
    {
        if (! app(Entitlements::class)->allowsFor($organization, 'data_backup_restore')) {
            $this->subscribeOrganizationTo($organization, 'pro');
        }

        $this->actingAs($actor)->withSession(['organization_id' => $organization->id])
            ->post('/data-imports', ['file' => $file])
            ->assertSessionHasNoErrors();

        return DataImport::withoutGlobalScope('organization')
            ->where('organization_id', $organization->id)
            ->where('requested_by', $actor->id)
            ->latest('id')
            ->firstOrFail();
    }

    private function confirmAs(Organization $organization, User $actor, DataImport $import): void
    {
        $this->actingAs($actor)->withSession(['organization_id' => $organization->id])
            ->post("/data-imports/{$import->ulid}/confirm")
            ->assertRedirect()
            ->assertSessionHasNoErrors();
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $mutate
     */
    private function rewriteBackup(UploadedFile $file, callable $mutate): UploadedFile
    {
        $copy = tempnam(sys_get_temp_dir(), 'lapis-2027-backup-').'.zip';
        copy($file->getPathname(), $copy);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $json = $mutate(json_decode((string) $zip->getFromName('backup-lapis.json'), true));
        $zip->addFromString('backup-lapis.json', (string) json_encode($json));
        $zip->close();

        return new UploadedFile($copy, 'backup.zip', 'application/zip', null, true);
    }
}
