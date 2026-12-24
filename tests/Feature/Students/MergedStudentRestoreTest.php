<?php

namespace Tests\Feature\Students;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\Import\Backup\BuildImportPlan;
use App\Support\Entitlements\Entitlements;
use App\Support\Import\Backup\BackupSchemaCompatibility;
use App\Support\Students\AbsorbedStudents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Students\Concerns\BuildsStudentMergeFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * UMA CÓPIA ANTERIOR À UNIÃO NÃO RECRIA O REGISTO ABSORVIDO (§10.25). O ulid absorvido encontra o
 * aluno que ficou, em todos os pontos do restauro, e o formato da cópia não mudou. Exportação e
 * importação REAIS, como na caderneta.
 */
class MergedStudentRestoreTest extends TestCase
{
    use BuildsStudentMergeFixtures, RefreshDatabase;

    private User $owner;

    private Organization $personal;

    private SchoolClass $class;

    private Student $kept;

    private Student $absorbed;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->freezeToday();

        [$this->owner, $this->personal] = $this->personalAccount();
        $this->class = $this->makeClass($this->personal, '8.º B', [$this->owner->id => 'owner']);
        $this->kept = $this->unenrolled($this->personal, 'Aluna Fictícia', ['school_number' => '90']);
        $this->absorbed = $this->enrolled($this->personal, $this->class, 'Aluna Fictícia Completa', number: 2);
        $this->accompany($this->personal, $this->absorbed, $this->owner, $this->owner);
    }

    private function backupUpload(): UploadedFile
    {
        if (! app(Entitlements::class)->allowsFor($this->personal, 'data_export')) {
            $this->subscribeOrganizationTo($this->personal, 'pro');
        }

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

    private function rewrite(UploadedFile $file, callable $change): UploadedFile
    {
        $copy = tempnam(sys_get_temp_dir(), 'lapis-unir-').'.zip';
        copy($file->getPathname(), $copy);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $json = json_decode((string) $zip->getFromName('backup-lapis.json'), true);
        $zip->addFromString('backup-lapis.json', (string) json_encode($change($json)));
        $zip->close();

        return new UploadedFile($copy, 'backup.zip', 'application/zip', null, true);
    }

    private function upload(UploadedFile $file): DataImport
    {
        if (! app(Entitlements::class)->allowsFor($this->personal, 'data_backup_restore')) {
            $this->subscribeOrganizationTo($this->personal, 'pro');
        }

        $this->actAs($this->owner, $this->personal)->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();

        return DataImport::withoutGlobalScope('organization')->where('organization_id', $this->personal->id)->latest('id')->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function planFor(DataImport $import): array
    {
        return $this->inTenant($this->personal, fn (): array => app(BuildImportPlan::class)->build($import->canonical_snapshot ?? [], $this->personal, $this->owner, []));
    }

    private function studentCount(): int
    {
        return Student::withoutGlobalScopes()->where('organization_id', $this->personal->id)->count();
    }

    #[Test]
    public function the_format_version_did_not_change(): void
    {
        $this->assertSame(56, BackupSchemaCompatibility::CURRENT, 'A unificação não muda o formato da cópia de segurança (a v52 é da M5; a v53 são as âncoras de leitura).');
    }

    #[Test]
    public function the_resolver_finds_the_survivor_by_the_absorbed_ulid_and_only_inside_the_organization(): void
    {
        $this->merge($this->owner, $this->personal, $this->kept, $this->absorbed);
        [, $other] = $this->personalAccount('Outra Professora');

        $found = AbsorbedStudents::idsByUlid($this->personal->id, [$this->kept->ulid, $this->absorbed->ulid, 'inexistente']);

        $this->assertSame([$this->kept->ulid => $this->kept->id, $this->absorbed->ulid => $this->kept->id], $found->all());
        $this->assertNull(AbsorbedStudents::idForUlid($other->id, $this->absorbed->ulid));
    }

    #[Test]
    public function restoring_a_file_from_before_the_merge_into_the_same_account_recreates_nothing(): void
    {
        $file = $this->backupUpload();
        $json = $this->backupJson($file);
        $this->assertContains($this->absorbed->ulid, array_column($json['students'], 'ulid'));

        $this->merge($this->owner, $this->personal, $this->kept, $this->absorbed);
        $students = $this->studentCount();
        $enrollments = DB::table('enrollments')->count();
        $accompaniments = DB::table('accompaniments')->count();

        $import = $this->upload($file);
        $plan = $this->planFor($import);

        $rows = collect($plan['rows']['students'])->keyBy('ulid');
        $this->assertSame('existing', $rows[$this->absorbed->ulid]['classification'], 'O ulid absorvido encontra o aluno que ficou.');
        $this->assertSame($this->kept->id, $rows[$this->absorbed->ulid]['existing_id']);
        $this->assertSame(0, $plan['counts']['students']['new'] ?? 0);
        $this->assertSame(0, $plan['counts']['students']['conflict'] ?? 0);

        $this->actAs($this->owner, $this->personal)->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame($students, $this->studentCount(), 'Nenhum registo absorvido voltou.');
        $this->assertSame($enrollments, DB::table('enrollments')->count());
        $this->assertSame($accompaniments, DB::table('accompaniments')->count());
        $this->assertNull(Student::withoutGlobalScopes()->where('ulid', $this->absorbed->ulid)->first());
    }

    #[Test]
    public function the_empty_enrollment_the_merge_removed_is_not_recreated_by_an_older_file(): void
    {
        $class = $this->makeClass($this->personal, '9.º Z', [$this->owner->id => 'owner']);
        $this->inTenant($this->personal, function () use ($class): void {
            foreach ([[$this->kept, '2026-09-14'], [$this->absorbed, '2026-10-05']] as [$student, $date]) {
                $class->enrollments()->create(['student_id' => $student->id, 'status' => 'active', 'enrolled_on' => $date]);
            }
        });
        $file = $this->backupUpload();

        $this->merge($this->owner, $this->personal, $this->kept, $this->absorbed);
        $active = fn (): int => DB::table('enrollments')->where('class_id', $class->id)->where('status', 'active')->count();
        $this->assertSame(1, $active());

        $import = $this->upload($file);
        $rows = collect($this->planFor($import)['rows']['enrollments'] ?? []);
        $this->assertNotEmpty($rows);
        $this->assertSame([], $rows->where('classification', 'new')->values()->all());
        $this->assertSame(1, $active());
    }

    #[Test]
    public function an_accompaniment_that_is_new_in_the_file_attaches_to_the_survivor_not_to_a_recreated_student(): void
    {
        $file = $this->backupUpload();
        $this->merge($this->owner, $this->personal, $this->kept, $this->absorbed);
        $students = $this->studentCount();

        // O acompanhamento do ficheiro já não existe com este ulid: restaura-se como novo.
        $changed = $this->rewrite($file, function (array $json): array {
            foreach ($json['accompaniments'] as &$row) {
                $row['ulid'] = strtolower((string) Str::ulid());
                $row['starts_on'] = '2026-09-01';
                $row['professional_email'] = $this->owner->email;
            }
            unset($row);

            return $json;
        });

        $import = $this->upload($changed);
        $row = collect($this->planFor($import)['rows']['accompaniments'])->first();

        $this->assertSame('new', $row['classification']);
        $this->assertSame($this->kept->id, $row['existing_student_id'] ?? null, 'Fica com o aluno que ficou.');

        $this->actAs($this->owner, $this->personal)->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame($students, $this->studentCount());
        $this->assertSame(2, DB::table('accompaniments')->where('student_id', $this->kept->id)->count());
    }

    #[Test]
    public function without_a_merge_the_absorbed_student_is_still_restored_as_before(): void
    {
        $file = $this->backupUpload();
        DB::table('enrollments')->delete();
        DB::table('accompaniments')->delete();
        DB::table('student_identities')->where('student_id', $this->absorbed->id)->delete();
        DB::table('students')->where('id', $this->absorbed->id)->delete();

        $plan = $this->planFor($this->upload($file));
        $rows = collect($plan['rows']['students'])->keyBy('ulid');

        $this->assertSame('new', $rows[$this->absorbed->ulid]['classification']);
    }

    #[Test]
    public function closing_a_personal_account_erases_the_discarded_identity_but_keeps_the_trace(): void
    {
        $merge = $this->merge($this->owner, $this->personal, $this->kept, $this->absorbed, 'kept');
        $this->assertNotNull(DB::table('student_merges')->where('id', $merge->id)->value('discarded_identity'));

        $removed = app(AnonymiseClosedAccount::class)->execute($this->owner);

        $row = DB::table('student_merges')->where('id', $merge->id)->first();
        $this->assertNull($row->discarded_identity, 'Os valores de identidade descartados saem com a conta.');
        $this->assertSame($this->absorbed->ulid, $row->absorbed_student_ulid);
        $this->assertSame(1, $removed['student_merge_identities']);
    }
}
