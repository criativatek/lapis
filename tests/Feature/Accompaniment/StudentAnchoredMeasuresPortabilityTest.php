<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionReview;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\Organization;
use App\Models\Student;
use App\Models\User;
use App\Services\Import\Backup\BuildImportPlan;
use App\Support\Entitlements\Entitlements;
use App\Support\Import\Backup\BackupSchemaCompatibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * As medidas ancoradas no aluno na exportação pessoal e no restauro (E13,
 * incremento F, esquema v35): viajam dentro do seu acompanhamento e só com ele se
 * restauram — numa conta pessoal, para a mesma conta. Numa instituição não se
 * restauram. Um ficheiro v34 continua a restaurar-se. Exportação e importação REAIS.
 */
class StudentAnchoredMeasuresPortabilityTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private const MOTIVE = 'MOTIVO-QUE-VIAJA-NO-FICHEIRO';

    private const GUIDANCE = 'EM-AULA-QUE-VIAJA-NO-FICHEIRO';

    private const NOTE = 'NOTA-DE-REVISAO-QUE-VIAJA';

    private User $owner;

    private Organization $personal;

    private Intervention $measure;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->freezeToday();

        [$this->owner, $this->personal] = $this->personalAccount();
        $student = $this->unenrolled($this->personal, 'X. Y.');
        $accompaniment = $this->accompany($this->personal, $student, $this->owner, $this->owner, ['purpose' => 'FINALIDADE-A']);

        $this->measure = $this->inTenant($this->personal, function () use ($accompaniment): Intervention {
            $measure = new Intervention;
            $measure->forceFill([
                'class_id' => null, 'student_id' => $accompaniment->student_id, 'accompaniment_id' => $accompaniment->id,
                'target_type' => InterventionTargetType::Student, 'domain_relation' => InterventionDomainRelation::None,
                'intervention_type' => InterventionType::Other, 'intervention_type_label' => 'Outro', 'title' => 'Leitura orientada',
                'motive_label' => self::MOTIVE, 'class_guidance' => self::GUIDANCE, 'application_context' => 'Recreio',
                'description' => 'Descrição fictícia.', 'description_source' => InterventionDescriptionSource::Manual,
                'status' => InterventionStatus::InProgress, 'started_on' => '2026-09-20', 'review_on' => '2026-11-30',
                'available_for_reports' => false, 'created_by' => $this->owner->id,
            ])->save();
            $measure->reviews()->create(['reviewed_on' => '2026-10-01', 'notes' => self::NOTE, 'decision' => 'maintain', 'reviewed_by' => $this->owner->id]);

            return $measure;
        });
    }

    private function backupUpload(): UploadedFile
    {
        $this->actAs($this->owner, $this->personal)->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $this->owner->id)->latest('id')->firstOrFail();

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
        $copy = tempnam(sys_get_temp_dir(), 'lapis-measures-').'.zip';
        copy($file->getPathname(), $copy);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $zip->addFromString('backup-lapis.json', (string) json_encode($mutate(json_decode((string) $zip->getFromName('backup-lapis.json'), true))));
        $zip->close();

        return new UploadedFile($copy, 'backup.zip', 'application/zip', null, true);
    }

    private function upload(Organization $organization, User $actor, UploadedFile $file): DataImport
    {
        if (! app(Entitlements::class)->allowsFor($organization, 'data_backup_restore')) {
            $this->subscribeOrganizationTo($organization, 'pro');
        }

        $this->actAs($actor, $organization)->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();

        return DataImport::withoutGlobalScope('organization')->where('organization_id', $organization->id)->latest('id')->firstOrFail();
    }

    private function confirm(Organization $organization, User $actor, DataImport $import): void
    {
        $this->actAs($actor, $organization)->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();
    }

    /** @return array<string, mixed> */
    private function planFor(DataImport $import, User $actor, Organization $organization): array
    {
        return $this->inTenant($organization, fn (): array => app(BuildImportPlan::class)->build($import->canonical_snapshot ?? [], $organization, $actor, []));
    }

    /** @return array{User, Organization, UploadedFile} */
    private function sameAccountElsewhere(UploadedFile $file): array
    {
        $actor = User::factory()->create(['email' => 'conta-dona-medidas@example.test']);
        $this->grantAccompaniment($actor->personalOrganization());
        $file = $this->rewriteBackup($file, function (array $json) use ($actor): array {
            foreach ($json['accompaniments'] as &$row) {
                $row['professional_email'] = $actor->email;
            }

            return $json;
        });

        return [$actor, $actor->personalOrganization(), $file];
    }

    #[Test]
    public function the_export_is_the_current_schema_and_carries_the_measures_inside_their_accompaniment(): void
    {
        $backup = $this->backupJson($this->backupUpload());

        $this->assertSame(44, BackupSchemaCompatibility::CURRENT);
        $this->assertSame(44, $backup['schema_version']);
        $row = $backup['accompaniments'][0]['measures'][0];
        $this->assertSame($this->measure->ulid, $row['ulid']);
        $this->assertSame(self::GUIDANCE, $row['class_guidance']);
        $this->assertSame('Recreio', $row['application_context']);
        $this->assertSame(self::NOTE, $row['reviews'][0]['notes']);
        $this->assertArrayNotHasKey('accompaniment_id', $row);
        $this->assertArrayNotHasKey('student_id', $row);
        // Nunca na coleção das medidas da turma.
        $this->assertNotContains($this->measure->ulid, array_column($backup['interventions'] ?? [], 'ulid'));
    }

    #[Test]
    public function the_same_account_restores_them_with_their_accompaniment_and_restoring_twice_never_duplicates(): void
    {
        [$actor, $destination, $file] = $this->sameAccountElsewhere($this->backupUpload());

        $import = $this->upload($destination, $actor, $file);
        $plan = $this->planFor($import, $actor, $destination);
        $this->assertSame(1, $plan['counts']['accompaniment_measures']['new']);
        $preview = (string) json_encode($plan['rows']['accompaniment_measures']);
        foreach ([self::MOTIVE, self::GUIDANCE, self::NOTE] as $secret) {
            $this->assertStringNotContainsString($secret, $preview);
        }

        $this->confirm($destination, $actor, $import);

        $this->inTenant($destination, function () use ($actor): void {
            $measure = Intervention::query()->sole();
            $this->assertNull($measure->class_id);
            $this->assertSame((int) Accompaniment::query()->sole()->id, (int) $measure->accompaniment_id);
            $this->assertSame(self::GUIDANCE, $measure->class_guidance);
            $this->assertSame($actor->id, (int) $measure->created_by);
            $this->assertFalse($measure->available_for_reports);
            $this->assertSame(self::NOTE, InterventionReview::query()->sole()->notes);
            $this->assertStringNotContainsString(self::GUIDANCE, (string) DB::table('interventions')->value('class_guidance'));
        });
        $this->assertSame(1, $import->fresh()->summary['accompaniment_measures_created']);

        $second = $this->upload($destination, $actor, $file);
        $this->assertSame(1, $this->planFor($second, $actor, $destination)['counts']['accompaniment_measures']['existing']);
        $this->confirm($destination, $actor, $second);
        $this->inTenant($destination, fn () => $this->assertSame(1, Intervention::query()->count()));
    }

    #[Test]
    public function into_an_institution_they_are_not_restored_and_the_preview_says_why(): void
    {
        $file = $this->backupUpload();
        $head = $this->plainUser('Responsável Fictícia');
        $school = $this->institution($head, [$this->owner]);

        $import = $this->upload($school, $head, $file);
        $plan = $this->planFor($import, $head, $school);

        $this->assertSame(1, $plan['counts']['accompaniment_measures']['unsupported']);
        $this->assertStringContainsString('instituição', (string) $plan['rows']['accompaniment_measures'][0]['reason']);

        $this->confirm($school, $head, $import);
        $this->inTenant($school, fn () => $this->assertSame(0, Intervention::query()->count()));
    }

    #[Test]
    public function a_schema_34_file_without_measures_restores_cleanly(): void
    {
        [$actor, $destination, $file] = $this->sameAccountElsewhere($this->backupUpload());
        $older = $this->rewriteBackup($file, function (array $json): array {
            $json['schema_version'] = 34;

            foreach ($json['accompaniments'] as &$row) {
                unset($row['measures']);
            }

            return $json;
        });

        $import = $this->upload($destination, $actor, $older);
        $this->confirm($destination, $actor, $import);

        $this->inTenant($destination, function (): void {
            $this->assertSame(1, Accompaniment::query()->count());
            $this->assertSame(0, Intervention::query()->count());
            $this->assertSame(1, Student::query()->count());
        });
    }

    #[Test]
    public function a_malformed_measure_is_refused_with_a_fixed_sentence_and_its_accompaniment_still_restores(): void
    {
        [$actor, $destination, $file] = $this->sameAccountElsewhere($this->backupUpload());
        $tampered = $this->rewriteBackup($file, function (array $json): array {
            $json['accompaniments'][0]['measures'][0]['status'] = 'nao-existe';

            return $json;
        });

        $import = $this->upload($destination, $actor, $tampered);
        $this->confirm($destination, $actor, $import);

        $this->inTenant($destination, function (): void {
            $this->assertSame(1, Accompaniment::query()->count());
            $this->assertSame(0, Intervention::query()->count());
        });
    }
}
