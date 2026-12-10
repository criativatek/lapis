<?php

namespace Tests\Feature\Accompaniment;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentNotebookContext;
use App\Models\StudentNotebookEntry;
use App\Models\StudentNotebookScope;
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
 * A caderneta pedagógica na exportação pessoal, no restauro e no encerramento de conta (§10.22;
 * esquema v41). Viajam só os registos vivos que o exportador escreveu; restauram-se numa conta
 * pessoal, para a mesma conta, com o contexto remapeado e sem nunca duplicar; numa instituição
 * não; um ficheiro anterior restaura como antes. Encerrar uma conta pessoal apaga-os.
 * Exportação e importação REAIS.
 */
class StudentNotebookPortabilityTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private User $owner;

    private Organization $personal;

    private SchoolClass $class;

    private Student $pupil;

    private Student $accompanied;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->freezeToday();

        [$this->owner, $this->personal] = $this->personalAccount();
        $this->class = $this->makeClass($this->personal, '8.º B', [$this->owner->id => 'owner']);
        $this->pupil = $this->enrolled($this->personal, $this->class, 'Aluna Fictícia Turma', number: 2);
        $this->accompanied = $this->unenrolled($this->personal, 'Aluno Fictício Acompanhado');
        $accompaniment = $this->accompany($this->personal, $this->accompanied, $this->owner, $this->owner);

        $this->write($this->owner, $this->personal, $this->pupil, ['body' => 'REGISTO-DA-TURMA', 'context' => "class:{$this->class->ulid}", 'scope' => 'student_teachers', 'occurred_on' => '2026-10-02']);
        $this->write($this->owner, $this->personal, $this->accompanied, ['body' => 'REGISTO-DO-ACOMPANHAMENTO', 'context' => "accompaniment:{$accompaniment->ulid}", 'scope' => 'accompaniment', 'kind' => 'useful_strategy']);
        $this->write($this->owner, $this->personal, $this->pupil, ['body' => 'REGISTO-ELIMINADO']);
        $this->inTenant($this->personal, fn () => StudentNotebookEntry::query()->get()->firstWhere('body', 'REGISTO-ELIMINADO')?->delete());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function write(User $actor, Organization $organization, Student $student, array $data): void
    {
        $this->actAs($actor, $organization)->post("/acompanhamento/alunos/{$student->ulid}/caderneta", $data + [
            'kind' => 'achievement', 'body' => 'x', 'occurred_on' => '2026-10-15', 'context' => 'general', 'scope' => 'private',
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function backupUpload(User $user, Organization $organization): UploadedFile
    {
        if (! app(Entitlements::class)->allowsFor($organization, 'data_export')) {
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
     * O ficheiro como se escrito pela conta que o restaura (o autor identifica-se pelo email).
     */
    private function signedBy(UploadedFile $file, User $actor, ?callable $also = null): UploadedFile
    {
        $copy = tempnam(sys_get_temp_dir(), 'lapis-caderneta-').'.zip';
        copy($file->getPathname(), $copy);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $json = json_decode((string) $zip->getFromName('backup-lapis.json'), true);

        foreach (['accompaniments' => 'professional_email', 'student_notebook_entries' => 'author_email'] as $collection => $field) {
            foreach ($json[$collection] as &$row) {
                $row[$field] = $actor->email;
            }
            unset($row);
        }

        $zip->addFromString('backup-lapis.json', (string) json_encode($also === null ? $json : $also($json)));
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

    /** @return array<string, mixed> */
    private function planFor(DataImport $import, User $actor, Organization $organization): array
    {
        return $this->inTenant($organization, fn (): array => app(BuildImportPlan::class)->build($import->canonical_snapshot ?? [], $organization, $actor, []));
    }

    /** @return array{User, Organization} */
    private function freshPersonal(): array
    {
        $actor = User::factory()->create(['email' => 'destino-caderneta@example.test']);
        $this->grantAccompaniment($actor->personalOrganization());

        return [$actor, $actor->personalOrganization()];
    }

    #[Test]
    public function the_export_carries_the_exporters_live_entries_with_their_contexts(): void
    {
        $backup = $this->backupJson($this->backupUpload($this->owner, $this->personal));

        $this->assertGreaterThanOrEqual(41, BackupSchemaCompatibility::CURRENT);
        $this->assertSame(BackupSchemaCompatibility::CURRENT, $backup['schema_version']);
        $this->assertContains('student_notebook_entries', $backup['capabilities']);
        $this->assertCount(2, $backup['student_notebook_entries']);

        $rows = collect($backup['student_notebook_entries'])->keyBy('body');
        $row = $rows['REGISTO-DA-TURMA'];
        $this->assertSame([
            'ulid', 'student_ulid', 'author_email', 'kind', 'body', 'occurred_on', 'context', 'class_ulid', 'accompaniment_ulid', 'scope', 'created_at', 'edited_at',
        ], array_keys($row));
        $this->assertSame($this->pupil->ulid, $row['student_ulid']);
        $this->assertSame('class', $row['context']);
        $this->assertSame($this->class->ulid, $row['class_ulid']);
        $this->assertSame('student_teachers', $row['scope']);
        $this->assertSame('2026-10-02', $row['occurred_on']);
        $this->assertSame('accompaniment', $rows['REGISTO-DO-ACOMPANHAMENTO']['context']);
        $this->assertNotNull($rows['REGISTO-DO-ACOMPANHAMENTO']['accompaniment_ulid']);
        $this->assertArrayNotHasKey('REGISTO-ELIMINADO', $rows->all());
    }

    #[Test]
    public function an_institution_export_carries_only_the_exporters_own_entries(): void
    {
        $head = $this->plainUser('Responsável Fictícia');
        $teacher = $this->plainUser('Professora Fictícia');
        $colleague = $this->plainUser('Colega Fictício');
        $school = $this->institution($head, [$teacher, $colleague]);
        $class = $this->makeClass($school, '9.º C', [$teacher->id => 'owner', $colleague->id => 'co_teacher']);
        $student = $this->enrolled($school, $class, 'Aluno Fictício Escola', number: 1);

        $this->write($teacher, $school, $student, ['body' => 'DA-PROFESSORA', 'scope' => 'student_teachers']);
        $this->write($colleague, $school, $student, ['body' => 'DO-COLEGA', 'scope' => 'private']);

        $rows = $this->backupJson($this->backupUpload($colleague, $school))['student_notebook_entries'];
        $this->assertSame(['DO-COLEGA'], array_column($rows, 'body'));
    }

    #[Test]
    public function the_same_account_restores_them_and_twice_never_duplicates(): void
    {
        [$actor, $destination] = $this->freshPersonal();
        $file = $this->signedBy($this->backupUpload($this->owner, $this->personal), $actor);

        $import = $this->upload($destination, $actor, $file);
        $plan = $this->planFor($import, $actor, $destination);
        $this->assertSame(2, $plan['counts']['student_notebook_entries']['new']);
        $this->assertStringNotContainsString('REGISTO-DA-TURMA', (string) json_encode($plan['rows']['student_notebook_entries'], JSON_UNESCAPED_UNICODE));

        $this->actAs($actor, $destination)->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, $import->fresh()->summary['student_notebook_entries_created']);

        $this->inTenant($destination, function () use ($actor): void {
            $entries = StudentNotebookEntry::query()->with(['student', 'schoolClass', 'accompaniment'])->get()->keyBy('body');
            $this->assertCount(2, $entries);

            $class = $entries['REGISTO-DA-TURMA'];
            $this->assertSame((int) $actor->id, (int) $class->author_id);
            $this->assertSame(StudentNotebookContext::SchoolClass, $class->context);
            $this->assertSame('8.º B', $class->schoolClass?->label);
            $this->assertSame((int) $class->organization_id, (int) $class->schoolClass?->organization_id);
            $this->assertSame(StudentNotebookScope::StudentTeachers, $class->scope);
            $this->assertSame('2026-10-02', $class->occurred_on->toDateString());
            $this->assertSame(0, $class->lock_version);

            $accompanied = $entries['REGISTO-DO-ACOMPANHAMENTO'];
            $this->assertSame(StudentNotebookContext::Accompaniment, $accompanied->context);
            $this->assertSame((int) $actor->id, (int) $accompanied->accompaniment?->user_id);
            $this->assertSame((int) $accompanied->student_id, (int) $accompanied->accompaniment?->student_id);

            // Cada registo no aluno do destino, e cifrado como na origem.
            $this->assertTrue($entries->every(fn (StudentNotebookEntry $entry): bool => (int) $entry->student->organization_id === (int) $entry->organization_id));
            $this->assertStringNotContainsString('REGISTO-DA-TURMA', (string) json_encode(DB::table('student_notebook_entries')->get()->all()));
        });

        $second = $this->upload($destination, $actor, $file);
        $counts = $this->planFor($second, $actor, $destination)['counts']['student_notebook_entries'];
        $this->assertSame(0, $counts['new'] ?? 0);
        $this->assertSame(2, $counts['existing']);
    }

    #[Test]
    public function into_the_same_organization_nothing_is_duplicated(): void
    {
        $file = $this->signedBy($this->backupUpload($this->owner, $this->personal), $this->owner);

        $import = $this->upload($this->personal, $this->owner, $file);
        $this->assertSame(2, $this->planFor($import, $this->owner, $this->personal)['counts']['student_notebook_entries']['existing']);

        $this->actAs($this->owner, $this->personal)->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(3, StudentNotebookEntry::withoutGlobalScope('organization')->withTrashed()->count());
    }

    #[Test]
    public function an_entry_written_by_another_account_is_not_restored_and_a_missing_context_becomes_general(): void
    {
        [$actor, $destination] = $this->freshPersonal();
        $file = $this->signedBy($this->backupUpload($this->owner, $this->personal), $actor, function (array $json): array {
            foreach ($json['student_notebook_entries'] as &$row) {
                if ($row['body'] === 'REGISTO-DO-ACOMPANHAMENTO') {
                    $row['author_email'] = 'outra-conta@example.test';
                } else {
                    // Uma turma que o ficheiro não leva: o registo fica «geral».
                    $row['class_ulid'] = strtolower((string) Str::ulid());
                }
            }
            unset($row);

            return $json;
        });

        $import = $this->upload($destination, $actor, $file);
        $counts = $this->planFor($import, $actor, $destination)['counts']['student_notebook_entries'];
        $this->assertSame(1, $counts['invalid']);
        $this->assertSame(1, $counts['new']);

        $this->actAs($actor, $destination)->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();
        $entry = $this->inTenant($destination, fn () => StudentNotebookEntry::query()->sole());
        $this->assertSame('REGISTO-DA-TURMA', $entry->body);
        $this->assertSame(StudentNotebookContext::General, $entry->context);
        $this->assertNull($entry->class_id);
    }

    #[Test]
    public function an_invalid_row_in_the_file_is_reported_and_left_out(): void
    {
        [$actor, $destination] = $this->freshPersonal();
        $file = $this->signedBy($this->backupUpload($this->owner, $this->personal), $actor, function (array $json): array {
            $json['student_notebook_entries'][0]['scope'] = 'all_teachers';

            return $json;
        });

        $import = $this->upload($destination, $actor, $file);
        $this->assertCount(1, collect($import->canonical_snapshot['validation_issues'] ?? [])->where('domain', 'student_notebook_entries'));
        $this->assertCount(1, $import->canonical_snapshot['student_notebook_entries']);
    }

    #[Test]
    public function into_an_institution_none_is_restored(): void
    {
        $file = $this->backupUpload($this->owner, $this->personal);
        $head = $this->plainUser('Responsável Fictícia');
        $school = $this->institution($head, [$this->owner]);

        $plan = $this->planFor($this->upload($school, $head, $file), $head, $school);

        $this->assertSame(2, $plan['counts']['student_notebook_entries']['unsupported']);
        $this->assertStringContainsString('instituição', (string) $plan['rows']['student_notebook_entries'][0]['reason']);
    }

    #[Test]
    public function an_older_file_without_the_collection_restores_as_before(): void
    {
        [$actor, $destination] = $this->freshPersonal();
        $older = $this->signedBy($this->backupUpload($this->owner, $this->personal), $actor, function (array $json): array {
            unset($json['student_notebook_entries']);
            $json['schema_version'] = 39;
            $json['capabilities'] = array_values(array_diff($json['capabilities'], ['student_notebook_entries']));

            return $json;
        });

        $import = $this->upload($destination, $actor, $older);
        $plan = $this->planFor($import, $actor, $destination);

        $this->assertSame([], $plan['rows']['student_notebook_entries']);
        $this->assertTrue($plan['can_confirm']);

        $this->actAs($actor, $destination)->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(0, $import->fresh()->summary['student_notebook_entries_created']);
    }

    #[Test]
    public function closing_a_personal_account_removes_its_entries_and_an_institution_keeps_them(): void
    {
        $head = $this->plainUser('Responsável Fictícia');
        $leaving = User::factory()->create(['name' => 'Professora Que Sai']);
        $school = $this->institution($head, [$leaving]);
        $class = $this->makeClass($school, '9.º C', [$leaving->id => 'owner']);
        $student = $this->enrolled($school, $class, 'Aluno Fictício Escola', number: 1);
        $this->write($leaving, $school, $student, ['body' => 'DA-ESCOLA', 'scope' => 'student_teachers']);

        $removed = app(AnonymiseClosedAccount::class)->execute($this->owner);
        $this->assertSame(3, $removed['student_notebook_entries']);
        $this->assertSame(0, StudentNotebookEntry::withoutGlobalScope('organization')->withTrashed()->where('organization_id', $this->personal->id)->count());

        $removed = app(AnonymiseClosedAccount::class)->execute($leaving);
        $this->assertSame(0, $removed['student_notebook_entries']);
        $this->assertSame('DA-ESCOLA', $this->inTenant($school, fn () => StudentNotebookEntry::query()->sole()->body));
    }
}
