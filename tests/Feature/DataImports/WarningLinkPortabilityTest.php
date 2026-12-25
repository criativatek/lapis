<?php

namespace Tests\Feature\DataImports;

use App\Models\AcademicYear;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Enrollment;
use App\Models\EvidenceRecord;
use App\Models\EvidenceRecordConsequence;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\Subject;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;
use ZipArchive;

/**
 * Schema v57 — «Advertência (G2) associada aos factos» na cópia de segurança, por uma exportação e
 * um restauro REAIS: `severity_scheme` em cada registo e a coleção `evidence_record_consequences`
 * (ulids e autor, nada mais). Uma ligação só se escreve entre dois registos que o MESMO restauro
 * escreve como novos e válidos; qualquer outra cai em silêncio e conta no resumo. Um ficheiro ≤54
 * restaura sem ligações e com a leitura histórica. Dados fictícios.
 */
class WarningLinkPortabilityTest extends TestCase
{
    use RefreshDatabase;
    use SubscribesOrganizations;

    private User $teacher;

    private Organization $organization;

    private SchoolClass $class;

    private Enrollment $ana;

    private Enrollment $bruno;

    private EvidenceRecord $first;

    private EvidenceRecord $second;

    private EvidenceRecord $warning;

    private EvidenceRecord $historical;

    protected function setUp(): void
    {
        parent::setUp();
        // Passo B (a Fase 1 ligada): o que estes testes provam é o comportamento com a chave ligada;
        // RecordPhaseOneGateTest prova o passo A.
        config(['lapis.records_phase_one_enabled' => true]);
        Storage::fake('local');

        $this->teacher = User::factory()->create(['email' => 'professora.advertencias@example.test']);
        $this->organization = $this->teacher->personalOrganization();

        $this->inTenant($this->organization, function (): void {
            $year = AcademicYear::factory()->recycle($this->organization)->create(['label' => '2025/2026', 'starts_on' => '2025-09-01', 'ends_on' => '2026-08-31']);
            $subject = Subject::factory()->recycle($this->organization)->create(['name' => 'Ciências Fictícias']);
            $this->class = SchoolClass::factory()->recycle($this->organization)->create(['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => '6.º Z']);
            $this->class->teachers()->attach($this->teacher, ['role' => 'owner']);

            $this->ana = $this->student('Ana Fictícia', 1);
            $this->bruno = $this->student('Bruno Fictício', 2);

            $this->first = $this->record(['kind' => 'missing_material', 'occurred_at' => '2025-10-01']);
            $this->second = $this->record(['kind' => 'missing_material', 'occurred_at' => '2025-10-06']);
            $this->warning = $this->record(['kind' => 'incident', 'disciplinary_severity' => 'g2', 'severity_scheme' => '2026-12', 'occurred_at' => '2025-10-06']);
            $this->historical = $this->record(['kind' => 'incident', 'disciplinary_severity' => 'g2', 'description' => 'Antiga.', 'occurred_at' => '2025-09-20']);

            foreach ([$this->first, $this->second] as $fact) {
                EvidenceRecordConsequence::create(['consequence_record_id' => $this->warning->id, 'fact_record_id' => $fact->id, 'created_by' => $this->teacher->id]);
            }
        });
    }

    // --- Fixtures ----------------------------------------------------------------

    private function inTenant(Organization $organization, callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($organization, $callback);
    }

    private function student(string $name, int $number): Enrollment
    {
        $student = Student::factory()->recycle($this->organization)->create();
        StudentIdentity::create(['student_id' => $student->id, 'organization_id' => $this->organization->id, 'display_name' => $name]);

        return Enrollment::create(['class_id' => $this->class->id, 'student_id' => $student->id, 'class_number' => $number, 'enrolled_on' => '2025-09-01', 'status' => 'active', 'is_late_entry' => false]);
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
        $copy = tempnam(sys_get_temp_dir(), 'lapis-warning-backup-').'.zip';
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

    private function restoreInto(UploadedFile $file, User $actor, Organization $organization): DataImport
    {
        if (! app(Entitlements::class)->allowsFor($organization, 'data_backup_restore')) {
            $this->subscribeOrganizationTo($organization, 'pro');
        }

        $this->actingAs($actor)->withSession(['organization_id' => $organization->id])->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();
        $import = DataImport::withoutGlobalScope('organization')->where('organization_id', $organization->id)->where('requested_by', $actor->id)->latest('id')->firstOrFail();

        $this->actingAs($actor)->withSession(['organization_id' => $organization->id])->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();

        return $import->fresh();
    }

    /**
     * @return array{User, Organization}
     */
    private function anotherAccount(): array
    {
        $other = User::factory()->create(['email' => 'outra.professora@example.test']);

        return [$other, $other->personalOrganization()];
    }

    // --- Tests -----------------------------------------------------------------------

    #[Test]
    public function the_backup_carries_the_scheme_and_the_links_by_ulid_only(): void
    {
        $json = $this->backupJson($this->backupUpload());

        $this->assertContains('evidence_record_consequences', $json['capabilities']);

        $records = collect($json['evidence_records'])->keyBy('ulid');
        $this->assertSame('2026-12', $records[$this->warning->ulid]['severity_scheme']);
        $this->assertNull($records[$this->historical->ulid]['severity_scheme']);
        $this->assertNull($records[$this->first->ulid]['severity_scheme']);

        $this->assertEqualsCanonicalizing([
            ['consequence_ulid' => $this->warning->ulid, 'fact_ulid' => $this->first->ulid, 'created_by_email' => 'professora.advertencias@example.test'],
            ['consequence_ulid' => $this->warning->ulid, 'fact_ulid' => $this->second->ulid, 'created_by_email' => 'professora.advertencias@example.test'],
        ], $json['evidence_record_consequences']);

        $encoded = (string) json_encode($json['evidence_record_consequences']);
        $this->assertStringNotContainsString('"id"', $encoded);
        $this->assertStringNotContainsString('organization_id', $encoded);
        $this->assertStringNotContainsString('Fictíci', $encoded);
    }

    #[Test]
    public function a_deleted_record_never_exports_its_links(): void
    {
        $this->inTenant($this->organization, fn () => EvidenceRecord::query()->whereKey($this->first->id)->delete());

        $json = $this->backupJson($this->backupUpload());

        $this->assertSame([$this->second->ulid], array_column($json['evidence_record_consequences'], 'fact_ulid'));
    }

    #[Test]
    public function a_full_round_trip_restores_the_links_and_both_readings(): void
    {
        [$other, $destination] = $this->anotherAccount();

        $import = $this->restoreInto($this->backupUpload(), $other, $destination);

        $this->assertSame(2, $import->summary['evidence_record_consequences_created']);
        $this->assertSame(0, $import->summary['evidence_record_consequences_dropped']);

        $this->inTenant($destination, function () use ($other): void {
            $warning = EvidenceRecord::query()->where('kind', 'incident')->where('occurred_at', '>=', '2025-10-01')->sole();
            $historical = EvidenceRecord::query()->where('kind', 'incident')->where('occurred_at', '<', '2025-10-01')->sole();

            $this->assertSame('Advertência (G2)', $warning->severityLabel());
            $this->assertSame('Advertência / Falta de material (G2)', $historical->severityLabel());
            $this->assertCount(2, $warning->motivatingFacts);
            $this->assertSame(['missing_material'], $warning->motivatingFacts->pluck('kind.value')->unique()->values()->all());

            // The file's author is someone else: the link takes the restored warning's author, and the
            // person restoring when that one is unknown too (the column is required).
            $this->assertSame([$warning->created_by ?? $other->id], EvidenceRecordConsequence::query()->pluck('created_by')->unique()->values()->all());
            $this->assertSame([(int) $warning->organization_id], EvidenceRecordConsequence::query()->pluck('organization_id')->unique()->values()->all());
        });
    }

    #[Test]
    public function an_orphan_or_invalid_link_is_dropped_and_counted_never_an_error(): void
    {
        $file = $this->rewriteBackup($this->backupUpload(), function (array $json): array {
            // A link to a record the file does not carry.
            $json['evidence_record_consequences'][] = ['consequence_ulid' => $this->warning->ulid, 'fact_ulid' => '01JZZZZZZZZZZZZZZZZZZZZZZZ', 'created_by_email' => null];
            // A link that breaks the rules: the historical warning as a "fact".
            $json['evidence_record_consequences'][] = ['consequence_ulid' => $this->warning->ulid, 'fact_ulid' => $this->historical->ulid, 'created_by_email' => null];
            // Another student's fact.
            $json['evidence_records'][] = array_merge(collect($json['evidence_records'])->firstWhere('ulid', $this->first->ulid), [
                'ulid' => '01JYYYYYYYYYYYYYYYYYYYYYYY',
                'enrollment_ulid' => $this->bruno->ulid,
            ]);
            $json['evidence_record_consequences'][] = ['consequence_ulid' => $this->warning->ulid, 'fact_ulid' => '01JYYYYYYYYYYYYYYYYYYYYYYY', 'created_by_email' => null];

            return $json;
        });

        [$other, $destination] = $this->anotherAccount();
        $import = $this->restoreInto($file, $other, $destination);

        $this->assertSame(2, $import->summary['evidence_record_consequences_created']);
        $this->assertSame(3, $import->summary['evidence_record_consequences_dropped']);
        $this->assertSame(2, $this->inTenant($destination, fn (): int => EvidenceRecordConsequence::query()->count()));
    }

    /**
     * Revisão da #494: o restauro segue as regras de associar — uma ocorrência G2 HISTÓRICA nunca
     * recebe factos, e um facto de um dia posterior ao da advertência também não.
     */
    #[Test]
    public function a_link_to_a_historical_g2_or_to_a_later_fact_is_dropped(): void
    {
        $file = $this->rewriteBackup($this->backupUpload(), function (array $json): array {
            $first = collect($json['evidence_records'])->firstWhere('ulid', $this->first->ulid);
            // Um facto do mesmo aluno, posterior à advertência (06/10), ainda sem ligação.
            $json['evidence_records'][] = array_merge($first, ['ulid' => '01JXXXXXXXXXXXXXXXXXXXXXXX', 'occurred_at' => '2025-10-20']);
            $json['evidence_record_consequences'][] = ['consequence_ulid' => $this->warning->ulid, 'fact_ulid' => '01JXXXXXXXXXXXXXXXXXXXXXXX', 'created_by_email' => null];
            // Outro facto, ligado à ocorrência G2 histórica.
            $json['evidence_records'][] = array_merge($first, ['ulid' => '01JWWWWWWWWWWWWWWWWWWWWWWW', 'occurred_at' => '2025-09-15']);
            $json['evidence_record_consequences'][] = ['consequence_ulid' => $this->historical->ulid, 'fact_ulid' => '01JWWWWWWWWWWWWWWWWWWWWWWW', 'created_by_email' => null];

            return $json;
        });

        [$other, $destination] = $this->anotherAccount();
        $import = $this->restoreInto($file, $other, $destination);

        $this->assertSame(2, $import->summary['evidence_record_consequences_created']);
        $this->assertSame(2, $import->summary['evidence_record_consequences_dropped']);
        $this->assertSame(2, $this->inTenant($destination, fn (): int => EvidenceRecordConsequence::query()->count()));
    }

    #[Test]
    public function a_restore_into_the_same_account_never_links_records_that_already_exist(): void
    {
        $this->inTenant($this->organization, fn () => EvidenceRecordConsequence::query()->delete());

        $import = $this->restoreInto($this->backupUpload(), $this->teacher, $this->organization);

        // Every record is `existing`: nothing is new, so no link is written from the file.
        $this->assertSame(0, $import->summary['evidence_record_consequences_created']);
        $this->assertSame(0, $this->inTenant($this->organization, fn (): int => EvidenceRecordConsequence::query()->count()));
    }

    #[Test]
    public function an_old_backup_restores_without_links_and_with_the_historical_reading(): void
    {
        $old = $this->rewriteBackup($this->backupUpload(), function (array $json): array {
            $json['schema_version'] = 54;
            unset($json['evidence_record_consequences'], $json['record_material_preferences']);
            $json['capabilities'] = array_values(array_diff($json['capabilities'], ['evidence_record_consequences', 'record_material_preferences']));

            foreach ($json['evidence_records'] as &$row) {
                unset($row['unavailability_reason'], $row['quick_phrases'], $row['lesson_ulid'], $row['materials'], $row['severity_scheme']);
            }

            return $json;
        });

        [$other, $destination] = $this->anotherAccount();
        $import = $this->restoreInto($old, $other, $destination);

        $this->assertSame(4, $import->summary['evidence_records_created']);
        $this->assertSame(0, $import->summary['evidence_record_consequences_created']);

        $this->inTenant($destination, function (): void {
            $this->assertSame(0, EvidenceRecordConsequence::query()->count());
            $this->assertSame(0, EvidenceRecord::query()->whereNotNull('severity_scheme')->count());
            $this->assertSame(['Advertência / Falta de material (G2)'], EvidenceRecord::query()->where('kind', 'incident')->get()->map->severityLabel()->unique()->values()->all());
        });
    }

    #[Test]
    public function an_unknown_scheme_reads_as_the_historical_one(): void
    {
        $file = $this->rewriteBackup($this->backupUpload(), function (array $json): array {
            foreach ($json['evidence_records'] as &$row) {
                if ($row['kind'] === 'incident') {
                    $row['severity_scheme'] = '2099-01';
                }
            }

            return $json;
        });

        [$other, $destination] = $this->anotherAccount();
        $this->restoreInto($file, $other, $destination);

        $this->assertSame(0, $this->inTenant($destination, fn (): int => EvidenceRecord::query()->whereNotNull('severity_scheme')->count()));
    }
}
