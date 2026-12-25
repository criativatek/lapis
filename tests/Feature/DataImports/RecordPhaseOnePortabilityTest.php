<?php

namespace Tests\Feature\DataImports;

use App\Domain\Records\MaterialCatalogue;
use App\Models\AcademicYear;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Enrollment;
use App\Models\EvidenceRecord;
use App\Models\EvidenceRecordMaterial;
use App\Models\Lesson;
use App\Models\LessonStatus;
use App\Models\Organization;
use App\Models\RecordMaterialPreference;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\Subject;
use App\Models\User;
use App\Services\Import\Backup\BuildImportPlan;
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
 * Schema v57 — a Fase 1 dos registos na cópia de segurança, por uma exportação e um restauro
 * REAIS: os tipos e o estado novos, o motivo, as chaves das frases, a aula de origem, os
 * materiais (dentro do registo, só com ele) e as preferências do catálogo. Um ficheiro ≤54
 * restaura como antes. Dados fictícios.
 */
class RecordPhaseOnePortabilityTest extends TestCase
{
    use RefreshDatabase;
    use SubscribesOrganizations;

    private User $teacher;

    private Organization $organization;

    private SchoolClass $class;

    private Enrollment $ana;

    private Lesson $lesson;

    private EvidenceRecord $missing;

    private EvidenceRecord $equipment;

    private EvidenceRecord $observation;

    private EvidenceRecord $notApplicable;

    private string $customKey;

    protected function setUp(): void
    {
        parent::setUp();
        // Passo B (a Fase 1 ligada): o que estes testes provam é o comportamento com a chave ligada;
        // RecordPhaseOneGateTest prova o passo A.
        config(['lapis.records_phase_one_enabled' => true]);
        Storage::fake('local');

        $this->teacher = User::factory()->create(['email' => 'professora.registos@example.test']);
        $this->organization = $this->teacher->personalOrganization();
        $this->customKey = MaterialCatalogue::newCustomKey();

        $this->inTenant($this->organization, function (): void {
            $year = AcademicYear::factory()->recycle($this->organization)->create(['label' => '2025/2026', 'starts_on' => '2025-09-01', 'ends_on' => '2026-08-31']);
            $subject = Subject::factory()->recycle($this->organization)->create(['name' => 'Ciências Fictícias']);
            $this->class = SchoolClass::factory()->recycle($this->organization)->create(['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => '6.º Z']);
            $this->class->teachers()->attach($this->teacher, ['role' => 'owner']);

            $student = Student::factory()->recycle($this->organization)->create();
            StudentIdentity::create(['student_id' => $student->id, 'organization_id' => $this->organization->id, 'display_name' => 'Ana Fictícia']);
            $this->ana = Enrollment::create(['class_id' => $this->class->id, 'student_id' => $student->id, 'class_number' => 1, 'enrolled_on' => '2025-09-01', 'status' => 'active', 'is_late_entry' => false]);

            $this->lesson = Lesson::create([
                'class_id' => $this->class->id, 'starts_at' => '2025-10-06 09:30:00', 'ends_at' => '2025-10-06 10:20:00',
                'status' => LessonStatus::Taught, 'created_by' => $this->teacher->id,
            ]);

            $this->missing = $this->record(['kind' => 'missing_material']);
            $this->material($this->missing, 'textbook', 'Manual escolar');
            $this->material($this->missing, $this->customKey, 'Flauta');

            $this->equipment = $this->record(['kind' => 'equipment_unavailable', 'unavailability_reason' => 'broken', 'lesson_id' => $this->lesson->id]);
            $this->material($this->equipment, 'digital_kit_laptop', 'Kit digital — computador portátil');

            $this->observation = $this->record(['kind' => 'behaviour_observation', 'quick_phrases' => ['disruption.talked_during_explanation'], 'description' => 'Conversou durante a explicação.']);
            $this->notApplicable = $this->record(['kind' => 'homework', 'homework_status' => 'not_applicable']);

            RecordMaterialPreference::create(['user_id' => $this->teacher->id, 'material_key' => 'textbook', 'hidden' => true, 'position' => 0]);
            RecordMaterialPreference::create(['user_id' => $this->teacher->id, 'material_key' => $this->customKey, 'label' => 'Flauta', 'position' => 2]);
        });
    }

    // --- Fixtures ----------------------------------------------------------------

    private function inTenant(Organization $organization, callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($organization, $callback);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function record(array $attributes): EvidenceRecord
    {
        return EvidenceRecord::create(array_merge([
            'class_id' => $this->class->id, 'enrollment_id' => $this->ana->id, 'occurred_at' => '2025-10-06',
            'description' => '', 'created_by' => $this->teacher->id,
        ], $attributes));
    }

    private function material(EvidenceRecord $record, string $key, string $label): void
    {
        EvidenceRecordMaterial::create(['evidence_record_id' => $record->id, 'material_key' => $key, 'label' => $label]);
    }

    // --- Export / import plumbing ---------------------------------------------------

    private function backupUpload(): UploadedFile
    {
        $this->actingAs($this->teacher)->withSession(['organization_id' => $this->organization->id])->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $this->teacher->id)->latest('id')->firstOrFail();

        return new UploadedFile(Storage::disk('local')->path($export->disk_path), 'backup.zip', 'application/zip', null, true);
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $mutate
     */
    private function rewriteBackup(UploadedFile $file, callable $mutate): UploadedFile
    {
        $copy = tempnam(sys_get_temp_dir(), 'lapis-records-backup-').'.zip';
        copy($file->getPathname(), $copy);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $json = $mutate(json_decode((string) $zip->getFromName('backup-lapis.json'), true));
        $zip->addFromString('backup-lapis.json', (string) json_encode($json));
        $zip->close();

        return new UploadedFile($copy, 'backup.zip', 'application/zip', null, true);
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

    private function uploadInto(UploadedFile $file, User $actor, Organization $organization): DataImport
    {
        if (! app(Entitlements::class)->allowsFor($organization, 'data_backup_restore')) {
            $this->subscribeOrganizationTo($organization, 'pro');
        }

        $this->actingAs($actor)->withSession(['organization_id' => $organization->id])->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();

        return DataImport::withoutGlobalScope('organization')->where('organization_id', $organization->id)->where('requested_by', $actor->id)->latest('id')->firstOrFail();
    }

    /**
     * @return array{rows: array<string, array<int, array<string, mixed>>>, counts: array<string, array<string, int>>, can_confirm: bool}
     */
    private function planFor(DataImport $import, User $actor, Organization $organization): array
    {
        return $this->inTenant($organization, fn (): array => app(BuildImportPlan::class)->build($import->canonical_snapshot ?? [], $organization, $actor, $import->canonical_snapshot['validation_issues'] ?? []));
    }

    private function confirm(DataImport $import, User $actor, Organization $organization): DataImport
    {
        $this->actingAs($actor)->withSession(['organization_id' => $organization->id])->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();

        return $import->fresh();
    }

    // --- Tests -----------------------------------------------------------------------

    #[Test]
    public function the_backup_carries_the_new_fields_inside_each_record_and_the_preferences(): void
    {
        $json = $this->backupJson($this->backupUpload());

        $this->assertSame(57, BackupSchemaCompatibility::CURRENT);
        $this->assertSame(57, $json['schema_version']);
        $this->assertContains('record_material_preferences', $json['capabilities']);

        $records = collect($json['evidence_records'])->keyBy('ulid');

        $missing = $records->get($this->missing->ulid);
        $this->assertSame([['material_key' => 'textbook', 'label' => 'Manual escolar'], ['material_key' => $this->customKey, 'label' => 'Flauta']], $missing['materials']);
        $this->assertNull($missing['lesson_ulid']);
        $this->assertNull($missing['unavailability_reason']);

        $equipment = $records->get($this->equipment->ulid);
        $this->assertSame('equipment_unavailable', $equipment['kind']);
        $this->assertSame('broken', $equipment['unavailability_reason']);
        $this->assertSame($this->lesson->ulid, $equipment['lesson_ulid']);

        $this->assertSame(['disruption.talked_during_explanation'], $records->get($this->observation->ulid)['quick_phrases']);
        $this->assertSame('not_applicable', $records->get($this->notApplicable->ulid)['homework_status']);

        $this->assertEqualsCanonicalizing([
            ['material_key' => 'textbook', 'label' => null, 'hidden' => true, 'position' => 0],
            ['material_key' => $this->customKey, 'label' => 'Flauta', 'hidden' => false, 'position' => 2],
        ], $json['record_material_preferences']);

        $encoded = (string) json_encode($json['record_material_preferences']).json_encode($missing['materials']);
        $this->assertStringNotContainsString('"id"', $encoded);
        $this->assertStringNotContainsString('organization_id', $encoded);
        $this->assertStringNotContainsString('user_id', $encoded);
    }

    #[Test]
    public function a_clone_into_another_account_restores_everything_and_links_the_cloned_lesson(): void
    {
        $file = $this->backupUpload();
        $other = User::factory()->create(['email' => 'outra.professora@example.test']);
        $destination = $other->personalOrganization();

        $import = $this->confirm($this->uploadInto($file, $other, $destination), $other, $destination);
        $this->assertSame(4, $import->summary['evidence_records_created']);

        $this->inTenant($destination, function () use ($other): void {
            $records = EvidenceRecord::query()->with(['materials', 'lesson'])->get()->keyBy(fn (EvidenceRecord $record): string => $record->kind->value);
            $this->assertCount(4, $records);

            $missing = $records->get('missing_material');
            $this->assertSame(['textbook', $this->customKey], $missing->materials->pluck('material_key')->all());
            $this->assertSame(['Manual escolar', 'Flauta'], $missing->materials->pluck('label')->all());
            $this->assertSame([(int) $missing->organization_id], array_values(array_unique($missing->materials->pluck('organization_id')->all())));

            $equipment = $records->get('equipment_unavailable');
            $this->assertSame('broken', $equipment->unavailability_reason?->value);
            $this->assertNotNull($equipment->lesson);
            $this->assertSame($equipment->class_id, $equipment->lesson->class_id);
            $this->assertNotSame($this->lesson->id, $equipment->lesson_id);

            $this->assertSame(['disruption.talked_during_explanation'], $records->get('behaviour_observation')->quick_phrases);
            $this->assertSame('not_applicable', $records->get('homework')->homework_status?->value);

            $preferences = RecordMaterialPreference::query()->where('user_id', $other->id)->get()->keyBy('material_key');
            $this->assertTrue($preferences->get('textbook')?->hidden);
            $this->assertSame('Flauta', $preferences->get($this->customKey)?->label);
        });
    }

    #[Test]
    public function a_restore_never_overrides_a_choice_already_made_in_the_destination(): void
    {
        $file = $this->backupUpload();
        $other = User::factory()->create();
        $destination = $other->personalOrganization();

        $this->inTenant($destination, fn () => RecordMaterialPreference::create(['user_id' => $other->id, 'material_key' => 'textbook', 'hidden' => false, 'position' => 5]));

        $this->confirm($this->uploadInto($file, $other, $destination), $other, $destination);

        $this->inTenant($destination, function () use ($other): void {
            $textbook = RecordMaterialPreference::query()->where('user_id', $other->id)->where('material_key', 'textbook')->sole();
            $this->assertFalse($textbook->hidden);
            $this->assertSame(5, $textbook->position);
        });
    }

    #[Test]
    public function a_record_deleted_in_the_destination_never_receives_materials_from_the_file(): void
    {
        $file = $this->backupUpload();

        $this->inTenant($this->organization, fn () => $this->missing->delete());
        $before = $this->inTenant($this->organization, fn (): int => EvidenceRecordMaterial::query()->count());

        $import = $this->uploadInto($file, $this->teacher, $this->organization);
        $plan = $this->planFor($import, $this->teacher, $this->organization);
        $this->assertSame('deleted', collect($plan['rows']['evidence_records'])->firstWhere('ulid', $this->missing->ulid)['classification']);

        $this->confirm($import, $this->teacher, $this->organization);

        $this->inTenant($this->organization, function () use ($before): void {
            $this->assertSame($before, EvidenceRecordMaterial::query()->count());
            $this->assertSame(0, EvidenceRecordMaterial::query()->where('evidence_record_id', $this->missing->id)->ofLiveRecords()->count());
            $this->assertSame(1, EvidenceRecordMaterial::query()->ofLiveRecords()->count());
        });
    }

    #[Test]
    public function an_old_backup_without_the_new_fields_restores_as_before(): void
    {
        $old = $this->rewriteBackup($this->backupUpload(), function (array $json): array {
            $json['schema_version'] = 54;
            unset($json['record_material_preferences']);
            $json['capabilities'] = array_values(array_diff($json['capabilities'], ['record_material_preferences']));
            // A v54 file knows neither the new kinds nor «não aplicável».
            $json['evidence_records'] = array_values(array_filter($json['evidence_records'], fn (array $row): bool => in_array($row['kind'], ['missing_material'], true)));

            foreach ($json['evidence_records'] as &$row) {
                unset($row['unavailability_reason'], $row['quick_phrases'], $row['lesson_ulid'], $row['materials']);
            }

            return $json;
        });

        $other = User::factory()->create();
        $destination = $other->personalOrganization();
        $import = $this->confirm($this->uploadInto($old, $other, $destination), $other, $destination);

        $this->assertSame(1, $import->summary['evidence_records_created']);

        $this->inTenant($destination, function () use ($other): void {
            $record = EvidenceRecord::query()->sole();
            $this->assertSame('missing_material', $record->kind->value);
            $this->assertNull($record->quick_phrases);
            $this->assertNull($record->unavailability_reason);
            $this->assertNull($record->lesson_id);
            $this->assertSame(0, EvidenceRecordMaterial::query()->count());
            $this->assertSame(0, RecordMaterialPreference::query()->where('user_id', $other->id)->count());
        });
    }

    #[Test]
    public function an_unknown_phrase_or_a_malformed_material_falls_alone_never_the_record(): void
    {
        $file = $this->rewriteBackup($this->backupUpload(), function (array $json): array {
            foreach ($json['evidence_records'] as &$row) {
                if ($row['kind'] === 'missing_material') {
                    $row['materials'][] = ['material_key' => 'textbook', 'label' => 'Repetido'];
                    $row['materials'][] = ['material_key' => 'not a key', 'label' => 'X'];
                    $row['quick_phrases'] = ['disruption.talked_during_explanation'];
                }
            }

            return $json;
        });

        $other = User::factory()->create();
        $destination = $other->personalOrganization();
        $this->confirm($this->uploadInto($file, $other, $destination), $other, $destination);

        $this->inTenant($destination, function (): void {
            $record = EvidenceRecord::query()->where('kind', 'missing_material')->with('materials')->sole();
            $this->assertSame(['textbook', $this->customKey], $record->materials->pluck('material_key')->all());
            $this->assertSame('Manual escolar', $record->materials->first()?->label);
            // A phrase of another kind is not this record's.
            $this->assertNull($record->quick_phrases);
        });
    }
}
